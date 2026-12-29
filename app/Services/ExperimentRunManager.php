<?php

namespace App\Services;

use App\Enums\ExperimentRunStatus;
use App\Models\ExperimentRun;
use App\Research\ComparativeProtocol;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Creates and transitions controlled research runs.
 */
class ExperimentRunManager
{
    public function __construct(private readonly ExperimentRunContext $context)
    {
    }

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes = []): ExperimentRun
    {
        $validated = Validator::make($attributes, [
            'tracking_mode' => ['nullable', 'in:client_only,server_augmented'],
            'blocking_mode' => ['nullable', 'in:none,controlled,actual', function ($key, $mode, $fail) use ($attributes) {
                if ($mode === 'actual' && ! ComparativeProtocol::matches($attributes, (array) ($attributes['metadata'] ?? []))) {
                    $fail('Actual blocking requires a verified comparative extension profile.');
                }
            }],
            'privacy_mode' => ['nullable', 'in:standard,javascript_disabled'],
            'consent_mode' => ['nullable', 'in:full,partial,none'],
            'browser' => ['nullable', 'string', 'max:255'],
            'browser_version' => ['nullable', 'string', 'max:255'],
            'metadata' => ['nullable', 'array'],
        ])->validate();

        return ExperimentRun::create(Arr::only($validated, [
            'tracking_mode', 'blocking_mode', 'privacy_mode', 'consent_mode',
            'browser', 'browser_version', 'metadata',
        ]));
    }

    public function start(ExperimentRun $run): ExperimentRun
    {
        return $run->transitionTo(ExperimentRunStatus::Running);
    }

    public function complete(ExperimentRun $run): ExperimentRun
    {
        $run = $run->transitionTo(ExperimentRunStatus::Completed);
        $this->context->clearIfCurrent($run);

        return $run;
    }

    public function fail(ExperimentRun $run, ?string $reason = null): ExperimentRun
    {
        if ($reason !== null) {
            $metadata = $run->metadata ?? [];
            $metadata['failure_reason'] = str($reason)->limit(500)->toString();
            $run->forceFill(['metadata' => $metadata])->save();
        }

        $run = $run->transitionTo(ExperimentRunStatus::Failed);
        $this->context->clearIfCurrent($run);

        return $run;
    }
}
