<?php

namespace App\Tracking;

use App\Models\ExperimentRun;
use App\Research\ComparativeProtocol;

final class TrackingProviders
{
    public const META_PILOTS = ['controlled', 'javascript_disabled', 'unblocked'];

    public static function ga4Validation(ExperimentRun $run): bool
    {
        return ($run->metadata['experiment_family'] ?? null) === 'ga4_validation';
    }

    public static function metaValidation(ExperimentRun $run): bool
    {
        return ($run->metadata['experiment_family'] ?? null) === 'meta_validation';
    }

    public static function metaPilot(?ExperimentRun $run): bool
    {
        return $run && self::metaValidation($run)
            && in_array($run->metadata['meta_pilot'] ?? null, self::META_PILOTS, true);
    }

    public static function comparative(ExperimentRun $run): bool
    {
        return ($run->metadata['experiment_family'] ?? null) === 'comparative';
    }

    public static function cookieFreeMeta(ExperimentRun $run): bool
    {
        return self::metaPilot($run) || self::comparative($run);
    }

    public static function consented(string $provider, ?string $consent): bool
    {
        return match ($provider) {
            'ga4' => in_array($consent, ['full', 'partial'], true),
            'meta' => $consent === 'full',
            default => false,
        };
    }

    public static function allows(ExperimentRun $run, string $provider): bool
    {
        if (! self::consented($provider, $run->consent_mode)) {
            return false;
        }
        if (self::comparative($run)) {
            return ($run->metadata['provider'] ?? null) === $provider
                && ComparativeProtocol::matches($run->getAttributes(), $run->metadata);
        }

        if ($provider === 'ga4') {
            return ! self::metaValidation($run);
        }

        return $provider === 'meta'
            && ! self::ga4Validation($run)
            && ($run->metadata['experiment_family'] ?? null) !== 'privacy_consent'
            && ! in_array($run->metadata['collection_role'] ?? null, ['final', 'final_supplementary'], true);
    }
}
