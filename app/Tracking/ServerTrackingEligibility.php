<?php

namespace App\Tracking;

use App\Models\GroundTruthEvent;

class ServerTrackingEligibility
{
    public function allows(GroundTruthEvent $event): bool
    {
        $run = $event->experimentRun;
        if (! $run || $run->tracking_mode !== 'server_augmented') {
            return false;
        }

        // Only a validated comparative cell can opt into partial GA4 delivery.
        return TrackingProviders::comparative($run)
            ? TrackingProviders::allows($run, $run->metadata['provider'] ?? '')
            : $run->consent_mode === 'full';
    }
}
