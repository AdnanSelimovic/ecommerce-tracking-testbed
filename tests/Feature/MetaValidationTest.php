<?php

namespace Tests\Feature;

use App\Jobs\DispatchServerTracking;
use App\Models\ExperimentRun;
use App\Models\GroundTruthEvent;
use App\Models\Product;
use App\Models\ServerTrackingAttempt;
use App\Models\ServerTrackingDispatch;
use App\Tracking\RetryableTrackingException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MetaValidationTest extends TestCase
{
    private const COOKIE = 'fb.1.1700000000000.123456';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'tracking.ga4.enabled' => true, 'tracking.ga4.measurement_id' => 'G-EXCLUDED',
            'tracking.ga4.server_enabled' => true, 'tracking.ga4.server_measurement_id' => 'G-SERVER',
            'tracking.meta.enabled' => true, 'tracking.meta.pixel_id' => '12345',
            'tracking.meta.capi_enabled' => true, 'tracking.meta.capi_access_token' => 'mock-credential',
            'tracking.meta.capi_test_event_code' => 'TEST123',
        ]);
    }

    private function start(array $overrides = [])
    {
        return $this->postJson(route('research.automation.runs.create'), $overrides + [
            'tracking_mode' => 'server_augmented', 'consent_mode' => 'full',
            'privacy_mode' => 'standard', 'blocking_mode' => 'none',
            'browser' => 'chromium', 'browser_version' => '153',
            'metadata' => ['experiment_family' => 'meta_validation',
                'collection_role' => 'engineering_validation', 'observation_window_ms' => 10000],
        ]);
    }

    private function deliver(ServerTrackingDispatch $dispatch): void
    {
        app()->call([new DispatchServerTracking($dispatch->id), 'handle']);
    }

    private function pilot(string $condition): array
    {
        return [
            'blocking_mode' => $condition === 'controlled' ? 'controlled' : 'none',
            'privacy_mode' => $condition === 'javascript_disabled' ? 'javascript_disabled' : 'standard',
            'metadata' => [
                'experiment_family' => 'meta_validation', 'collection_role' => 'engineering_validation',
                'meta_pilot' => $condition, 'observation_window_ms' => 10000, 'headed' => true,
                'routing_enabled' => true, 'service_workers' => 'block',
                'routing_policy' => 'controlled-meta-routing-v1', 'javascript_enabled' => $condition !== 'javascript_disabled',
            ],
        ];
    }

    public function test_unblocked_pilot_keeps_pixel_but_excludes_cookies_before_queueing_and_delivery(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $pilot = $this->pilot('unblocked');
        $this->start(['blocking_mode' => 'controlled'] + $pilot)->assertUnprocessable();
        $this->start($pilot)->assertCreated();
        $product = Product::factory()->create();
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])->withHeader('User-Agent', 'Test browser');
        $this->get(route('products.show', $product))->assertSee('"pixel_id":"12345"', false)->assertDontSee('G-EXCLUDED');
        $this->withUnencryptedCookie('_fbp', self::COOKIE)->withUnencryptedCookie('_fbc', self::COOKIE)
            ->post(route('cart.store'), ['product_id' => $product->id, 'quantity' => 1])->assertRedirect();
        Queue::assertPushedOn('meta-pilot', DispatchServerTracking::class);
        $this->assertSame(['meta', 'meta'], ServerTrackingDispatch::pluck('provider')->all());
        foreach (ServerTrackingDispatch::all() as $dispatch) {
            $this->assertArrayNotHasKey('fbp', $dispatch->request_context);
            $this->assertArrayNotHasKey('fbc', $dispatch->request_context);
            $this->deliver($dispatch);
            $this->assertSame(['client_user_agent' => 'Test browser', 'client_ip_address' => '::1'],
                $dispatch->refresh()->request_payload['data'][0]['user_data']);
        }
        Http::assertSentCount(2);
    }

    private function ga4Control(): array
    {
        $control = $this->pilot('unblocked');
        unset($control['metadata']['meta_pilot']);
        $control['metadata']['experiment_family'] = 'ga4_validation';
        $control['metadata']['routing_policy'] = 'controlled-ga4-routing-v1';

        return $control;
    }

    public function test_ga4_control_records_failed_attempt_without_leaking_transport_details(): void
    {
        $this->start($this->ga4Control())->assertCreated();
        $this->get(route('products.show', Product::factory()->create()));
        $dispatch = ServerTrackingDispatch::sole();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('private request details'));
        try {
            $this->deliver($dispatch);
            $this->fail('Expected a retryable transport failure.');
        } catch (RetryableTrackingException $error) {
            $this->assertSame('GA4 delivery failed.', $error->getMessage());
        }
        $this->assertSame('failed', $dispatch->refresh()->status->value);
        $this->assertSame('GA4 delivery failed.', $dispatch->last_error_message);
        $attempt = $dispatch->attempts()->sole();
        $this->assertSame('connection_error', $attempt->outcome);
        $this->assertSame('GA4 delivery failed.', $attempt->error_message);
        $this->assertNull($attempt->http_status);
    }

    public function test_ga4_controls_exclude_both_meta_channels_and_use_a_dedicated_queue(): void
    {
        $control = $this->ga4Control();
        $this->start(['privacy_mode' => 'javascript_disabled'] + $control)->assertUnprocessable();
        $product = Product::factory()->create();
        foreach (['client_only', 'server_augmented'] as $mode) {
            $this->start(['tracking_mode' => $mode] + $control)->assertCreated();
            $this->get(route('products.show', $product))->assertSee('G-EXCLUDED')->assertSee('"pixel_id":null', false);
            if ($mode === 'client_only') {
                Queue::assertNothingPushed();
                $this->assertDatabaseCount('server_tracking_dispatches', 0);
            }
        }
        Queue::assertPushedOn('ga4-validation', DispatchServerTracking::class);
        $dispatch = ServerTrackingDispatch::sole();
        $this->assertSame('ga4', $dispatch->provider);
        Http::fake(['*google-analytics.com*' => Http::response('', 204)]);
        $this->deliver($dispatch);
        $this->assertSame('endpoint_accepted', $dispatch->refresh()->status->value);
        $this->assertSame($dispatch->groundTruthEvent->event_id, $dispatch->request_payload['events'][0]['params']['testbed_event_id']);
        config(['tracking.ga4.server_measurement_id' => 'G-EXCLUDED']);
        $this->start($control)->assertUnprocessable();
    }

    public function test_restricted_pilots_use_direct_local_peer_and_agent_only(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        foreach (['controlled' => '::1', 'javascript_disabled' => '127.0.0.1'] as $condition => $peer) {
            $this->start($this->pilot($condition))->assertCreated();
            $this->withServerVariables(['REMOTE_ADDR' => $peer])->withHeader('User-Agent', 'Test browser')
                ->get(route('products.show', Product::factory()->create()))->assertOk()->assertDontSee('G-EXCLUDED');
            $dispatch = ServerTrackingDispatch::latest('id')->firstOrFail();
            $this->assertSame('meta', $dispatch->provider);
            $this->deliver($dispatch);
            $payload = $dispatch->refresh()->request_payload;
            $this->assertSame(['client_user_agent' => 'Test browser', 'client_ip_address' => $peer], $payload['data'][0]['user_data']);
            $this->assertSame('TEST123', $payload['test_event_code']);
            $this->assertSame($dispatch->groundTruthEvent->event_id, $payload['data'][0]['event_id']);
        }
        Queue::assertPushedOn('meta-pilot', DispatchServerTracking::class);
        Queue::assertPushed(DispatchServerTracking::class, 2);
        Http::assertSentCount(2);
    }

    public function test_pilots_reject_mixed_conditions_and_fail_closed_without_a_local_peer(): void
    {
        $pilot = $this->pilot('controlled');
        $this->start(['privacy_mode' => 'javascript_disabled'] + $pilot)->assertUnprocessable();
        $this->start(['tracking_mode' => 'client_only'] + $pilot)->assertUnprocessable();
        $this->start(['consent_mode' => 'partial'] + $pilot)->assertUnprocessable();
        $this->start($pilot)->assertCreated();
        $this->withServerVariables(['REMOTE_ADDR' => ''])->withHeader('X-Forwarded-For', '127.0.0.1')
            ->get(route('products.show', Product::factory()->create()))->assertOk();
        $dispatch = ServerTrackingDispatch::sole();
        $this->assertArrayNotHasKey('client_ip_address', $dispatch->request_context);
        $this->deliver($dispatch);
        $this->assertSame('invalid_payload', ServerTrackingAttempt::sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_meta_funnel_preserves_each_uuid_and_maps_the_actual_browser_and_server_payloads(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1, 'messages' => [], 'fbtrace_id' => 'trace'])]);
        $this->start()->assertCreated();
        $product = Product::factory()->create(['price_minor' => 1234]);
        $responses = [$this->get(route('products.show', $product).'?ignore=yes')];
        $this->withUnencryptedCookie('_fbp', self::COOKIE);
        $this->post(route('cart.store'), ['product_id' => $product->id, 'quantity' => 2])->assertRedirect();
        $responses[] = $this->get(route('cart.index'));
        $responses[] = $this->get(route('checkout.show'));
        $responses[] = $this->followingRedirects()->post(route('checkout.store'));

        Queue::assertPushedOn('meta-validation', DispatchServerTracking::class);
        Queue::assertPushed(DispatchServerTracking::class, 4);
        $this->assertSame(4, ServerTrackingDispatch::count());
        $this->assertSame(4, GroundTruthEvent::count());
        $names = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'Purchase'];
        $product->update(['price_minor' => 9000]);
        foreach (ServerTrackingDispatch::orderBy('id')->get() as $i => $dispatch) {
            $this->assertSame('meta', $dispatch->provider);
            $responses[$i]->assertOk()->assertDontSee('G-EXCLUDED')->assertDontSee('mock-credential')->assertDontSee('TEST123');
            preg_match('/window\.testbedClientTracking = (.+);/', $responses[$i]->getContent(), $matches);
            $browser = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($browser['config']['meta']['enabled']);
            $this->assertFalse($browser['config']['ga4']['enabled']);
            $this->assertCount(1, $browser['events']);
            $pixel = $browser['events'][0]['meta'];
            $event = $dispatch->groundTruthEvent;
            $this->assertSame($event->event_id, $pixel['options']['eventID']);
            $this->assertSame($names[$i], $pixel['name']);
            $this->deliver($dispatch);
            $this->deliver($dispatch);
            $dispatch->refresh();
            $this->assertSame('endpoint_accepted', $dispatch->status->value);
            $payload = $dispatch->request_payload;
            $this->assertSame('TEST123', $payload['test_event_code']);
            $data = $payload['data'][0];
            $this->assertArrayNotHasKey('test_event_code', $data);
            $this->assertSame($event->event_id, $data['event_id']);
            $this->assertSame($names[$i], $data['event_name']);
            $this->assertSame($event->occurred_at->timestamp, $data['event_time']);
            $this->assertSame('website', $data['action_source']);
            $this->assertStringNotContainsString('?', $data['event_source_url']);
            $this->assertSame(['client_user_agent', 'fbp'], array_keys($data['user_data']));
            $this->assertSame(self::COOKIE, $data['user_data']['fbp']);
            $this->assertSame($pixel['params'], $data['custom_data']);
            $this->assertSame('EUR', $pixel['params']['currency']);
            $this->assertSame($i ? 24.68 : 12.34, $pixel['params']['value']);
            $this->assertSame([['id' => (string) $product->id, 'quantity' => $i ? 2 : 1, 'item_price' => 12.34]], $pixel['params']['contents']);
            $this->assertSame($i >= 2 ? 2 : null, $pixel['params']['num_items'] ?? null);
        }
        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('https://graph.facebook.com/v26.0/12345/events', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer mock-credential'));
            $this->assertSame('TEST123', $request['test_event_code']);
            $this->assertStringNotContainsString('mock-credential', $request->body());
        }
    }

    public function test_eligibility_is_scoped_by_family_role_and_consent(): void
    {
        $product = Product::factory()->create();
        $this->start(['tracking_mode' => 'client_only'])->assertCreated();
        $this->get(route('products.show', $product))->assertSee('"pixel_id":"12345"', false)->assertDontSee('G-EXCLUDED');
        Queue::assertNothingPushed();
        foreach ([['metadata' => [], 'consent_mode' => 'partial'],
            ['metadata' => ['experiment_family' => 'privacy_consent']],
            ['metadata' => ['collection_role' => 'final']]] as $options) {
            $this->start($options)->assertCreated();
            $this->get(route('products.show', $product))->assertSee('G-EXCLUDED')->assertDontSee('"pixel_id":"12345"', false);
        }
        $this->assertSame(['ga4', 'ga4'], ServerTrackingDispatch::pluck('provider')->all());
        $this->start(['metadata' => [], 'consent_mode' => 'none'])->assertCreated();
        $this->get(route('products.show', $product))->assertDontSee('testbedClientTracking');
        $this->assertSame(5, GroundTruthEvent::count());
    }

    public function test_validation_fails_closed_without_test_code_or_adequate_context(): void
    {
        $this->start(['consent_mode' => 'partial'])->assertUnprocessable();
        config(['tracking.meta.capi_test_event_code' => null]);
        $this->start()->assertUnprocessable();
        $this->assertSame(0, ExperimentRun::count());
        config(['tracking.meta.capi_test_event_code' => 'TEST123']);
        $this->start()->assertCreated();
        $this->get(route('products.show', Product::factory()->create()));
        $this->deliver(ServerTrackingDispatch::sole());
        $this->assertSame('invalid_payload', ServerTrackingAttempt::sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_rejection_transient_error_and_success_retain_safe_diagnostics(): void
    {
        $this->start()->assertCreated();
        $this->withUnencryptedCookie('_fbp', self::COOKIE)->get(route('products.show', Product::factory()->create()));
        Http::fakeSequence()->push(['events_received' => 0, 'messages' => ['mock-credential']])
            ->push(['error' => ['code' => 100, 'message' => 'mock-credential']], 400)
            ->push([], 503)->push(['events_received' => 1]);
        $dispatch = ServerTrackingDispatch::sole();
        $this->deliver($dispatch);
        $this->assertSame('provider_rejected', ServerTrackingAttempt::sole()->outcome);
        $this->deliver($dispatch);
        $this->assertSame(['error' => ['code' => 100]], $dispatch->fresh()->response_payload);
        try {
            $this->deliver($dispatch);
            $this->fail('Expected a retry.');
        } catch (RetryableTrackingException) {
            $this->assertSame('http_error', ServerTrackingAttempt::latest('id')->first()->outcome);
        }
        $this->deliver($dispatch);
        $this->assertSame('endpoint_accepted', $dispatch->refresh()->status->value);
        $this->assertStringNotContainsString('mock-credential', $dispatch->load('attempts')->toJson());
    }

    public function test_transport_exception_does_not_reach_evidence_or_the_worker_with_credentials(): void
    {
        $this->start()->assertCreated();
        $this->withUnencryptedCookie('_fbp', self::COOKIE)->get(route('products.show', Product::factory()->create()));
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('mock-credential'));
        $dispatch = ServerTrackingDispatch::sole();
        try {
            $this->deliver($dispatch);
            $this->fail('Expected safe retry exception.');
        } catch (RetryableTrackingException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('mock-credential', $e->getMessage());
        }
        $this->assertSame('connection_error', ServerTrackingAttempt::sole()->outcome);
        $this->assertStringNotContainsString('mock-credential', $dispatch->refresh()->load('attempts')->toJson());
    }
}
