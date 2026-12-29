<?php

namespace Tests\Feature;

use App\Jobs\DispatchServerTracking;
use App\Models\ExperimentRun;
use App\Models\Product;
use App\Models\ServerTrackingDispatch;
use App\Research\ComparativeProtocol;
use App\Research\ComparativeWorker;
use App\Tracking\Ga4ServerPayloadFactory;
use App\Tracking\TrackingProviders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ComparativeTest extends TestCase
{
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'queue.default' => 'database', 'queue.connections.database.connection' => 'sqlite',
            'tracking.ga4.enabled' => true, 'tracking.ga4.measurement_id' => 'G-BROWSER',
            'tracking.ga4.server_enabled' => true, 'tracking.ga4.server_measurement_id' => 'G-SERVER',
            'tracking.ga4.server_api_secret' => 'mock-secret',
            'tracking.meta.enabled' => true, 'tracking.meta.pixel_id' => '12345',
            'tracking.meta.capi_enabled' => true, 'tracking.meta.capi_access_token' => 'mock-token',
            'tracking.meta.graph_api_version' => 'v26.0', 'tracking.meta.capi_test_event_code' => 'TEST123',
        ]);
        $this->product = Product::factory()->create(['price_minor' => 12900, 'slug' => 'testbed-wireless-headphones']);
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])->withHeader('User-Agent', 'Test browser');
        $this->withUnencryptedCookie('_fbp', 'fb.1.1700000000000.1234')->withUnencryptedCookie('_fbc', 'fb.1.1700000000000.5678');
    }

    private function attributes(string $label): array
    {
        $experiment = str_starts_with($label, 'P') ? 'e2' : null;
        $spec = ComparativeProtocol::spec($experiment);
        $condition = $spec['conditions'][$label];
        $settings = $spec['fixed'] + array_intersect_key($condition, array_flip(['privacy_mode', 'consent_mode', 'javascript_enabled']));
        $position = array_search(array_search($label, array_keys($spec['conditions'])), $spec['first_round']) + 1;
        return [
            'browser' => 'chromium', 'browser_version' => $spec['fixed']['chromium_version'],
            'tracking_mode' => $condition['tracking_mode'], 'blocking_mode' => $condition['blocking_mode'],
            'privacy_mode' => $settings['privacy_mode'], 'consent_mode' => $settings['consent_mode'],
            'metadata' => $settings + [
                'experiment_family' => 'comparative', 'collection_role' => 'comparative_pilot',
                'collection_batch_id' => 'fixture', 'schedule_position' => $position,
                'provider' => $condition['provider'], 'condition_label' => $label, 'replication_index' => 1,
                'configuration' => ComparativeProtocol::configuration($experiment)['fingerprint'],
                'git_commit' => str_repeat('a', 40), 'git_dirty' => true,
            ],
        ];
    }

    private function start(string $label): ExperimentRun
    {
        $this->postJson(route('research.automation.runs.create'), $this->attributes($label))->assertCreated();
        return ExperimentRun::latest('id')->firstOrFail();
    }

    public function test_all_comparative_conditions_isolate_browser_and_queue_and_keep_cookies_out(): void
    {
        Queue::fake();
        foreach (str_split('ABCDEFGH') as $label) {
            $run = $this->start($label);
            $meta = $label >= 'E';
            $response = $this->get(route('products.show', $this->product))->assertOk();
            $response->assertSee($meta ? '"pixel_id":"12345"' : 'G-BROWSER', false)
                ->assertDontSee($meta ? 'G-BROWSER' : '"pixel_id":"12345"', false);
            $rows = ServerTrackingDispatch::where('experiment_run_id', $run->id)->get();
            if (str_contains('ACEG', $label)) {
                $this->assertCount(0, $rows);
                continue;
            }
            $d = $rows->sole();
            $this->assertSame($meta ? 'meta' : 'ga4', $d->provider);
            Queue::assertPushedOn(ComparativeProtocol::queue($run), DispatchServerTracking::class);
            if ($meta) {
                $this->assertArrayNotHasKey('fbp', $d->request_context);
                $this->assertArrayNotHasKey('fbc', $d->request_context);
                $this->assertSame('::1', $d->request_context['client_ip_address']);
            }
        }
        Queue::assertPushed(DispatchServerTracking::class, 4);
    }

    public function test_invalid_mappings_duplicate_positions_and_drift_fail_closed(): void
    {
        $attributes = $this->attributes('A');
        foreach (['provider' => null, 'condition_label' => 'B', 'headed' => false, 'configuration' => 'changed',
            'provider_mismatch' => 'meta', 'observation_window_ms' => 999, 'collection_role' => 'comparative_final'] as $key => $value) {
            $bad = $attributes;
            $bad['metadata'][$key === 'provider_mismatch' ? 'provider' : $key] = $value;
            $this->postJson(route('research.automation.runs.create'), $bad)->assertUnprocessable();
        }
        $run = $this->start('A');
        $this->postJson(route('research.automation.runs.create'), $attributes)->assertUnprocessable();
        $run->metadata = ['experiment_family' => 'comparative'];
        $this->assertFalse(TrackingProviders::allows($run, 'meta'));
        $this->assertFalse(TrackingProviders::allows($run, 'ga4'));
        config(['tracking.ga4.server_measurement_id' => 'G-BROWSER']);
        $this->assertSame(1, Artisan::call('research:comparative-check', ['batch' => 'fixture']));
    }

    private function funnel(string $label): ExperimentRun
    {
        $run = $this->start($label);
        $this->get('http://ecommerce-tracking.test/products/'.$this->product->slug)->assertOk();
        $this->post('http://ecommerce-tracking.test/cart', ['product_id' => $this->product->id, 'quantity' => 1])->assertRedirect();
        $this->get('http://ecommerce-tracking.test/checkout')->assertOk();
        $this->post('http://ecommerce-tracking.test/checkout')->assertRedirect();
        $this->postJson(route('research.automation.runs.complete', $run))->assertOk();
        return $run->refresh();
    }

    private function collect(ExperimentRun $run): array
    {
        return app(ComparativeWorker::class)->collect($run, 'fixture', $run->metadata['schedule_position']);
    }

    public function test_actual_blocking_requires_pinned_e1_settings_and_activation(): void
    {
        $spec = ComparativeProtocol::spec('e1');
        $attributes = $this->attributes('A');
        $attributes['blocking_mode'] = 'actual';
        $create = route('research.automation.runs.create');
        $this->postJson($create, $attributes)->assertUnprocessable();
        $attributes['metadata'] = $spec['fixed'] + array_replace($attributes['metadata'], [
            'schedule_position' => array_search(8, $spec['first_round']) + 1, 'condition_label' => 'I',
            'configuration' => ComparativeProtocol::configuration('e1')['fingerprint'],
            'ubol_activation' => $spec['fixed']['ubol_runtime_sha256'],
        ]);
        foreach (['ubol_activation' => 'absent', 'ubol_mode' => 'basic', 'ubol_lists' => [],
            'ubol_sha256' => 'altered', 'profile' => 'shared'] as $key => $value) {
            $bad = $attributes;
            $bad['metadata'][$key] = $value;
            $this->postJson($create, $bad)->assertUnprocessable();
        }
        $this->postJson($create, $attributes)->assertCreated();
    }

    public function test_e2_server_rendered_funnels_respect_consent_and_keep_all_ground_truth(): void
    {
        Http::fake(['*google-analytics.com*' => Http::response('', 204),
            '*graph.facebook.com*' => Http::response(['events_received' => 1])]);
        foreach (ComparativeProtocol::spec('e2')['conditions'] as $label => $cell) {
            $run = $this->start($label);
            $meta = $cell['provider'] === 'meta';
            $allowed = $cell['consent_mode'] === 'full' || (! $meta && $cell['consent_mode'] === 'partial');
            $server = $allowed && $cell['tracking_mode'] === 'server_augmented';
            $base = 'http://ecommerce-tracking.test';
            $pages = [
                $this->get($base.'/products/'.$this->product->slug),
                $this->followingRedirects()->post($base.'/cart', ['product_id' => $this->product->id, 'quantity' => 1]),
                $this->get($base.'/checkout'),
                $this->followingRedirects()->post($base.'/checkout'),
            ];
            foreach ($pages as $page) {
                $page->assertOk()->assertSee('data-testid="javascript-disabled"', false);
                if ($allowed) {
                    // The JS-off treatment changes the browser, not the rendered consent.
                    $page->assertSee($meta ? '"pixel_id":"12345"' : 'G-BROWSER', false)
                        ->assertDontSee($meta ? 'G-BROWSER' : '"pixel_id":"12345"', false);
                    if ($cell['consent_mode'] === 'partial') {
                        $page->assertSee('"analytics_storage":"granted","ad_storage":"denied","ad_user_data":"denied","ad_personalization":"denied"', false);
                    }
                } else {
                    $page->assertDontSee('testbedClientTracking')->assertDontSee('G-BROWSER')->assertDontSee('"pixel_id":"12345"', false);
                }
            }
            $this->assertSame(['view_item','add_to_cart','begin_checkout','purchase'],
                $run->groundTruthEvents()->orderBy('id')->get()->map(fn ($e) => $e->event_name->value)->all());
            $this->postJson(route('research.automation.runs.complete', $run))->assertOk();
            $this->assertDatabaseCount('jobs', $server ? 4 : 0);
            $report = $this->collect($run->refresh());
            $this->assertNull($report['issue'], $label);
            $this->assertSame($server, $report['worker_started_at'] !== null);
            $this->assertCount($server ? 4 : 0, $report['dispatches']);
            $this->assertSame(0, $report['remaining_jobs']);
            foreach ($report['dispatches'] as $dispatch) {
                $this->assertSame($cell['provider'], $dispatch['provider']);
                $this->assertTrue($dispatch['acknowledged']);
            }
        }
        Http::assertSentCount(20);
        $partial = Http::recorded(fn ($request) => isset($request->data()['consent']));
        $this->assertCount(4, $partial);
        foreach ($partial as [$request]) {
            $this->assertSame(['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'], $request['consent']);
            $this->assertTrue(Ga4ServerPayloadFactory::analyticsOnly($request->data()));
            $this->assertFalse(Ga4ServerPayloadFactory::analyticsOnly($request->data() + ['user_data' => []]));
        }
    }

    public function test_e2_rejects_mislabeled_settings_and_detects_unexpected_dispatches(): void
    {
        Http::fake();
        $attributes = $this->attributes('P15');
        foreach (['protocol_version' => 1, 'experiment' => 'bad', 'javascript_enabled' => false,
            'consent_mode' => 'full', 'provider' => 'ga4', 'schedule_position' => 17] as $key => $value) {
            $bad = $attributes;
            $bad['metadata'][$key] = $value;
            $this->postJson(route('research.automation.runs.create'), $bad)->assertUnprocessable();
        }
        $run = $this->funnel('P15');
        $dispatch = ServerTrackingDispatch::create([
            'experiment_run_id' => $run->id, 'ground_truth_event_id' => $run->groundTruthEvents()->first()->id,
            'provider' => 'meta', 'status' => 'pending', 'target_id' => '12345', 'queued_at' => now(),
        ]);
        $this->assertSame('unexpected_dispatch', $this->collect($run)['issue']);
        app()->call([new DispatchServerTracking($dispatch->id), 'handle']);
        $this->assertSame('invalid_payload', $dispatch->attempts()->sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_bounded_worker_keeps_rejections_and_advisories_without_raw_text(): void
    {
        Http::fakeSequence()->push(['events_received' => 1, 'messages' => ['private diagnostic']])
            ->push(['events_received' => 0])->push([], 400)->push(['events_received' => 1]);
        $run = $this->funnel('F');
        $this->assertSame(4, DB::table('jobs')->count());
        $evidence = $this->collect($run);
        $this->assertNull($evidence['issue']);
        $this->assertSame([true, false, false, true], $evidence['dispatches']->pluck('acknowledged')->all());
        $this->assertSame(1, $evidence['dispatches'][0]['attempts'][0]['message_count']);
        $this->assertStringNotContainsString('private diagnostic', json_encode($evidence));
        foreach (ServerTrackingDispatch::all() as $d) {
            $this->assertArrayNotHasKey('test_event_code', $d->request_payload);
            $this->assertSame(['client_user_agent' => 'Test browser', 'client_ip_address' => '::1'],
                $d->request_payload['data'][0]['user_data']);
        }
        $this->assertSame('dispatch_ownership_or_payload', $this->collect($run)['issue']);
        Http::assertSent(fn ($request) => $request['test_event_code'] === 'TEST123');
        Http::assertSentCount(4);
    }

    public function test_final_positions_validate_against_the_frozen_schedule_and_configuration(): void
    {
        $attributes = $this->attributes('E');
        $attributes['metadata'] = array_replace($attributes['metadata'], [
            'git_dirty' => false, 'collection_role' => 'comparative_final', 'replication_index' => 10,
            'schedule_position' => 73,
        ]);
        $this->postJson(route('research.automation.runs.create'), $attributes)->assertCreated();
        $this->assertSame(0, Artisan::call('research:comparative-check', ['batch' => 'fixture']));
        $check = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(73, $check['runs'][0]['position']);
        $this->assertSame($attributes['metadata']['configuration'], $check['fingerprint']);
        $this->assertSame(hash('sha256', '12345'), $check['destinations']['meta']);
        $this->assertStringNotContainsString('mock-secret', json_encode($check));
        $attributes['metadata']['schedule_position'] = 81;
        $this->postJson(route('research.automation.runs.create'), $attributes)->assertUnprocessable();
    }

    public function test_worker_stops_on_configuration_drift_or_reserved_jobs(): void
    {
        Http::fake();
        $run = $this->funnel('B');
        config(['tracking.ga4.server_measurement_id' => 'G-CHANGED']);
        $this->assertSame('configuration_or_run', $this->collect($run)['issue']);
        config(['tracking.ga4.server_measurement_id' => 'G-SERVER']);
        $row = DB::table('jobs')->first();
        DB::table('jobs')->where('id', $row->id)->update(['reserved_at' => now()->timestamp]);
        $this->assertSame('queue_ownership', $this->collect($run)['issue']);
        $this->assertDatabaseCount('jobs', 4);
        Http::assertNothingSent();
    }

    public function test_database_worker_records_released_retry_and_ga4_acknowledgments(): void
    {
        Http::fakeSequence()->push([], 503)->push('', 204)->push('', 204)->push('', 204)->push('', 204);
        $run = $this->funnel('D');
        $this->assertSame(0, Artisan::call('research:comparative-process', [
            'runId' => $run->run_id, 'batch' => 'fixture', 'position' => '6',
        ]));
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['remaining_jobs']);
        $d = $result['dispatches'][0];
        $this->assertSame(1, $d['retry_count']);
        $this->assertSame(['http_error', 'endpoint_accepted'], array_column($d['attempts'], 'outcome'));
        $this->assertTrue($d['acknowledged']);
        $this->assertIsInt($d['queue_wait_seconds']);
        Http::assertSentCount(5);
    }

    public function test_unrelated_job_even_with_same_queue_size_halts_before_any_attempt(): void
    {
        Http::fake();
        $run = $this->funnel('H');
        $row = DB::table('jobs')->first();
        $payload = json_decode($row->payload, true);
        $payload['data']['command'] = serialize((new DispatchServerTracking(999))->onQueue($row->queue)->afterCommit());
        DB::table('jobs')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
        $result = $this->collect($run);
        $this->assertSame('queue_ownership', $result['issue']);
        $this->assertSame(4, $result['remaining_jobs']);
        $this->assertDatabaseCount('server_tracking_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_client_only_check_leaves_other_queues_untouched(): void
    {
        Queue::pushOn('unrelated', new DispatchServerTracking(42));
        $result = $this->collect($this->funnel('C'));
        $this->assertNull($result['issue']);
        $this->assertCount(0, $result['dispatches']);
        $this->assertDatabaseCount('jobs', 1);
    }
}
