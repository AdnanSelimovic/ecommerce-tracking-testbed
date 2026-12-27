<?php

namespace App\Tracking;

use App\Models\ExperimentRun;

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

    public static function allows(ExperimentRun $run, string $provider): bool
    {
        if ($provider === 'ga4') {
            return ! self::metaValidation($run);
        }

        return $provider === 'meta'
            && ! self::ga4Validation($run)
            && $run->consent_mode === 'full'
            && ($run->metadata['experiment_family'] ?? null) !== 'privacy_consent'
            && ! in_array($run->metadata['collection_role'] ?? null, ['final', 'final_supplementary'], true);
    }
}
