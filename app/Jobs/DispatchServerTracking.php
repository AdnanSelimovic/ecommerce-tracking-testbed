<?php

namespace App\Jobs;

use App\Enums\ServerTrackingDispatchStatus;
use App\Models\ServerTrackingAttempt;
use App\Models\ServerTrackingDispatch;
use App\Tracking\Ga4ServerPayloadFactory;
use App\Tracking\MetaServerPayloadFactory;
use App\Tracking\RetryableTrackingException;
use App\Tracking\TrackingProviders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

class DispatchServerTracking implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [5, 30, 120];

    public function __construct(public int $dispatchId) {}

    public function handle(Ga4ServerPayloadFactory $ga4, MetaServerPayloadFactory $meta): void
    {
        $dispatch = ServerTrackingDispatch::with('groundTruthEvent.experimentRun')->findOrFail($this->dispatchId);
        if ($dispatch->status === ServerTrackingDispatchStatus::EndpointAccepted) return;
        $attempt = ServerTrackingAttempt::create(['server_tracking_dispatch_id' => $dispatch->id, 'attempt_number' => $dispatch->attempt_count + 1, 'started_at' => now(), 'outcome' => 'processing']);
        $dispatch->update(['status' => ServerTrackingDispatchStatus::Processing, 'attempt_count' => $attempt->attempt_number, 'first_attempted_at' => $dispatch->first_attempted_at ?? now()]);
        $started = microtime(true);
        $run = $dispatch->groundTruthEvent->experimentRun;
        $comparative = TrackingProviders::comparative($run);
        $ga4Validation = $dispatch->provider === 'ga4' && (TrackingProviders::ga4Validation($run) || $comparative);
        try {
            if (! TrackingProviders::allows($run, $dispatch->provider)
                || $run->tracking_mode !== 'server_augmented' || $dispatch->experiment_run_id !== $run->id
                || ($comparative ? $run->status->value !== 'completed' : $run->consent_mode !== 'full')) {
                throw new InvalidArgumentException('Invalid tracking dispatch.');
            }
            if ($dispatch->provider === 'ga4') {
                if ($ga4Validation && (! config('tracking.ga4.server_enabled') || $dispatch->target_id !== config('tracking.ga4.server_measurement_id'))) {
                    throw new InvalidArgumentException('GA4 validation destination changed.');
                }
                $payload = $ga4->make($dispatch->groundTruthEvent);
                $url = config('tracking.ga4.server_endpoint').'?measurement_id='.rawurlencode($dispatch->target_id).'&api_secret='.rawurlencode(config('tracking.ga4.server_api_secret'));
                $http = Http::connectTimeout(3)->timeout(10);
                if ($comparative) $started = microtime(true);
                $response = ($ga4Validation ? $http->withoutRedirecting() : $http)->post($url, $payload);
            } else {
                if (! config('tracking.meta.capi_enabled') || $dispatch->target_id !== config('tracking.meta.pixel_id')) {
                    throw new InvalidArgumentException('Meta configuration missing or destination changed.');
                }
                $payload = $meta->make($dispatch->groundTruthEvent, $this->metaContext($dispatch));
                $url = 'https://graph.facebook.com/'.($dispatch->api_version ?? config('tracking.meta.graph_api_version')).'/'.$dispatch->target_id.'/events';
                $http = Http::connectTimeout(3)->timeout(10)->withoutRedirecting()
                    ->withToken(config('tracking.meta.capi_access_token'));
                if ($comparative) $started = microtime(true);
                $response = $http->post($url, $payload);
                if ($comparative) unset($payload['test_event_code']);
            }
            $received = microtime(true);
            $body = $ga4Validation ? [] : ($response->json() ?? []);
            if ($dispatch->provider === 'meta') {
                $body = $this->metaEvidence(is_array($body) ? $body : []);
            }
            $accepted = $response->successful() && ($dispatch->provider === 'ga4'
                || (($body['events_received'] ?? null) === 1 && ! isset($body['error'])));
            $outcome = $accepted ? 'endpoint_accepted' : (($response->status() === 429 || $response->status() >= 500) ? 'http_error' : 'provider_rejected');
            $attempt->update(['finished_at' => now(), 'latency_ms' => (int) ((($comparative ? $received : microtime(true)) - $started) * 1000), 'http_status' => $response->status(), 'outcome' => $outcome, 'response_payload' => $body]);
            $dispatch->update(['request_payload' => $payload, 'response_payload' => $body, 'last_http_status' => $response->status(), 'status' => $accepted ? ServerTrackingDispatchStatus::EndpointAccepted : ServerTrackingDispatchStatus::Failed, 'accepted_at' => $accepted ? now() : null, 'failed_at' => $accepted ? null : now()]);
            if ($outcome === 'http_error') throw new RetryableTrackingException('Transient provider HTTP '.$response->status());
        } catch (RetryableTrackingException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($dispatch->provider === 'meta' || $ga4Validation) {
                // Never persist or rethrow a transport exception containing request details.
                $invalid = $exception instanceof InvalidArgumentException;
                $provider = $ga4Validation ? 'GA4' : 'Meta';
                $message = $invalid ? "Invalid {$provider} payload or configuration." : "{$provider} delivery failed.";
                $attempt->update(['finished_at' => now(), 'latency_ms' => (int) ((microtime(true) - $started) * 1000),
                    'outcome' => $invalid ? 'invalid_payload' : 'connection_error', 'error_message' => $message]);
                $dispatch->update(['status' => ServerTrackingDispatchStatus::Failed, 'failed_at' => now(),
                    'last_error_code' => class_basename($exception), 'last_error_message' => $message]);
                if ($invalid) {
                    return;
                }
                throw new RetryableTrackingException($message);
            }
            $attempt->update(['finished_at' => now(), 'latency_ms' => (int) ((microtime(true) - $started) * 1000), 'outcome' => 'connection_error', 'error_message' => $exception->getMessage()]);
            $dispatch->update(['status' => ServerTrackingDispatchStatus::Failed, 'failed_at' => now(), 'last_error_code' => class_basename($exception), 'last_error_message' => $exception->getMessage()]);
            throw $exception;
        }
    }

    private function metaContext(ServerTrackingDispatch $dispatch): array
    {
        $context = $dispatch->request_context ?? [];
        if (TrackingProviders::cookieFreeMeta($dispatch->groundTruthEvent->experimentRun)) {
            return $context;
        }
        // A new browser has no Pixel cookie on its first GET. Validation drains
        // after the funnel, when the same session has returned Pixel's cookie.
        if (! isset($context['fbp']) && TrackingProviders::metaValidation($dispatch->groundTruthEvent->experimentRun)) {
            $later = ServerTrackingDispatch::where('experiment_run_id', $dispatch->experiment_run_id)
                ->where('provider', 'meta')->where('id', '>', $dispatch->id)
                ->whereNotNull('request_context->fbp')->oldest('id')->first();
            if ($later) {
                $context['fbp'] = $later->request_context['fbp'];
            }
        }

        return $context;
    }

    private function metaEvidence(array $body): array
    {
        // Retain numeric diagnostics and trace references only. Provider error
        // text and messages can echo credentials or submitted parameters.
        $evidence = [];
        if (is_int($body['events_received'] ?? null)) {
            $evidence['events_received'] = $body['events_received'];
        }
        if (is_array($body['messages'] ?? null)) {
            $evidence['message_count'] = count($body['messages']);
        }
        if (isset($body['error'])) {
            $evidence['error'] = array_filter([
                'code' => $body['error']['code'] ?? null,
                'error_subcode' => $body['error']['error_subcode'] ?? null,
            ], 'is_int');
        }
        $trace = $body['fbtrace_id'] ?? $body['error']['fbtrace_id'] ?? null;
        if (is_string($trace) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $trace)
            && ! str_contains($trace, config('tracking.meta.capi_access_token'))) {
            $evidence['fbtrace_id'] = $trace;
        }

        return $evidence;
    }
}
