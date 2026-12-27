<?php

namespace App\Tracking;

use App\Models\GroundTruthEvent;
use App\Services\ExperimentRunContext;

class ClientTrackingDelivery
{
    public function __construct(
        private readonly ClientTrackingEligibility $eligibility,
        private readonly ClientTrackingQueue $queue,
        private readonly ClientTrackingPayloadFactory $payloads,
        private readonly Ga4ClientEventMapper $ga4,
        private readonly MetaClientEventMapper $meta,
        private readonly ExperimentRunContext $context,
    ) {
    }

    public function queueIfEligible(GroundTruthEvent $event): void
    {
        if ($this->eligibility->allows($event)) {
            $this->queue->queue($event);
        }
    }

    /** @return array{config: array<string, array<string, bool|string|null>>, events: array<int, array<string, mixed>>} */
    public function pullBrowserBootstrap(): array
    {
        $run = $this->context->current();
        $ga4 = $run && TrackingProviders::allows($run, 'ga4') && config('tracking.ga4.enabled');
        $meta = $run && TrackingProviders::allows($run, 'meta') && config('tracking.meta.enabled');

        $events = $this->queue->pull()
            ->filter(fn (GroundTruthEvent $event) => ($ga4 || $meta)
                && $this->eligibility->allowsRun($run) && $event->experiment_run_id === $run->id)
            ->values()
            ->map(function (GroundTruthEvent $event): array {
                $payload = $this->payloads->make($event);

                return [
                    'ground_truth_event_id' => $payload->groundTruthEventId,
                    'experiment_run_id' => $payload->experimentRunId,
                    'event_name' => $payload->eventName,
                    'value_minor' => $payload->valueMinor,
                    'occurred_at' => $payload->occurredAt,
                    'ga4' => $this->ga4->map($payload),
                    'meta' => $this->meta->map($payload),
                ];
            })
            ->all();

        return [
            'config' => [
                'ga4' => [
                    'enabled' => $ga4,
                    'measurement_id' => $ga4 ? config('tracking.ga4.measurement_id') : null,
                    'consent' => Ga4ConsentProfile::for($run?->consent_mode ?? 'none'),
                ],
                'meta' => [
                    'enabled' => $meta,
                    'pixel_id' => $meta ? config('tracking.meta.pixel_id') : null,
                ],
            ],
            'events' => $events,
        ];
    }
}
