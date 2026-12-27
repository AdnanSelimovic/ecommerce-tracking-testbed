<?php

namespace App\Tracking;

use App\Enums\ServerTrackingDispatchStatus;
use App\Jobs\DispatchServerTracking;
use App\Models\GroundTruthEvent;
use App\Models\ServerTrackingDispatch;
use App\Research\ComparativeProtocol;

class ServerTrackingScheduler
{
    public function __construct(private ServerTrackingEligibility $eligibility) {}

    public function schedule(GroundTruthEvent $event, array $requestContext = []): void
    {
        if (! $this->eligibility->allows($event)) {
            return;
        }

        $run = $event->experimentRun;
        foreach (['ga4', 'meta'] as $provider) {
            $meta = $provider === 'meta';
            $ready = config($meta ? 'tracking.meta.capi_enabled' : 'tracking.ga4.server_enabled');
            if (! $ready || ! TrackingProviders::allows($run, $provider)) {
                continue;
            }

            $dispatch = ServerTrackingDispatch::firstOrCreate(
                ['ground_truth_event_id' => $event->id, 'provider' => $provider],
                [
                    'experiment_run_id' => $run->id,
                    'status' => ServerTrackingDispatchStatus::Pending,
                    'target_id' => config($meta ? 'tracking.meta.pixel_id' : 'tracking.ga4.server_measurement_id'),
                    'api_version' => $meta ? config('tracking.meta.graph_api_version') : null,
                    'queued_at' => now(),
                    'request_context' => $meta ? $requestContext : null,
                ]
            );

            if ($dispatch->wasRecentlyCreated) {
                $queue = match (true) {
                    TrackingProviders::comparative($run) => ComparativeProtocol::queue($run),
                    TrackingProviders::metaPilot($run) => 'meta-pilot',
                    TrackingProviders::metaValidation($run) => 'meta-validation',
                    TrackingProviders::ga4Validation($run) => 'ga4-validation',
                    default => 'tracking',
                };
                DispatchServerTracking::dispatch($dispatch->id)->onQueue($queue)->afterCommit();
            }
        }
    }
}
