<?php

namespace App\Research;

use App\Models\ExperimentRun;
use App\Models\Product;
use App\Tracking\TrackingProviders;
use RuntimeException;

final class ComparativeProtocol
{
    public static function spec(?string $experiment = null): array
    {
        static $legacy, $designs;

        $legacy ??= json_decode(file_get_contents(base_path('experiment-runner/comparative-protocol.json')), true, flags: JSON_THROW_ON_ERROR);
        if ($experiment === null) {
            return $legacy;
        }

        // Same versioned definitions as the runner. Leave the v1 configuration digest unchanged.
        $designs ??= json_decode(file_get_contents(base_path('experiment-runner/comparative-experiments.json')), true, flags: JSON_THROW_ON_ERROR);
        $spec = ($designs[$experiment] ?? throw new RuntimeException('Unknown experiment.')) + $legacy;
        $spec['version'] = 2;
        $spec['fixed'] += ['experiment' => $experiment, 'protocol_version' => 2];
        if ($experiment === 'e1') {
            $spec['fixed'] += $spec['browser_settings'];
            $spec['conditions'] = $legacy['conditions'] + $spec['conditions'];
        } else {
            unset($spec['fixed']['privacy_mode'], $spec['fixed']['consent_mode'], $spec['fixed']['javascript_enabled']);
        }
        foreach ($spec['conditions'] as &$cell) {
            $allowed = TrackingProviders::consented($cell['provider'], $cell['consent_mode'] ?? $spec['fixed']['consent_mode']);
            $cell['browser_expectation'] = ! $allowed ? 'consent_denied'
                : (($cell['javascript_enabled'] ?? true) ? 'enabled' : 'javascript_disabled');
            $cell['server_expectation'] = $cell['tracking_mode'] === 'client_only' ? 'client_only'
                : ($allowed ? 'enabled' : 'consent_denied');
        }

        return $spec;
    }

    public static function expectsServer(array $cell): bool
    {
        return $cell['tracking_mode'] === 'server_augmented' && ($cell['server_expectation'] ?? 'enabled') === 'enabled';
    }

    public static function queue(ExperimentRun $run): string
    {
        return 'comparative-'.$run->run_id;
    }

    // Only the opaque fingerprint and public destination digests leave PHP.
    public static function configuration(?string $experiment = null): array
    {
        $ga = config('tracking.ga4');
        $meta = config('tracking.meta');
        $spec = self::spec($experiment);
        $fixed = $spec['fixed'];
        $product = Product::where('slug', $fixed['product_slug'])->where('is_active', true)->first();
        $queue = config('queue.connections.database');
        $manifest = public_path('build/manifest.json');
        if (! app()->environment(['local', 'testing']) || ! filled(config('app.key'))
            || config('queue.default') !== 'database' || $queue['driver'] !== 'database'
            || ($queue['connection'] ?? config('database.default')) !== config('database.default')
            || $queue['table'] !== 'jobs' || ! $ga['enabled'] || ! $ga['server_enabled']
            || $ga['measurement_id'] === $ga['server_measurement_id']
            || $ga['server_endpoint'] !== 'https://www.google-analytics.com/mp/collect'
            || ! $meta['enabled'] || ! $meta['capi_enabled'] || $meta['graph_api_version'] !== 'v26.0'
            || ! filled($meta['capi_test_event_code']) || $product?->price_minor !== $fixed['value_minor']
            || config('testbed.currency') !== $fixed['currency']
            || (! app()->environment('testing') && (! is_file($manifest) || is_file(public_path('hot'))))) {
            throw new RuntimeException('Incompatible comparative configuration.');
        }
        $values = [$spec, $ga, $meta, $queue, $product->id, $product->name,
            config('database.default'), config('database.connections.'.config('database.default').'.database'),
            is_file($manifest) ? hash_file('sha256', $manifest) : null];

        return [
            'fingerprint' => hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), config('app.key')),
            'destinations' => [
                'ga4' => hash('sha256', $ga['measurement_id']),
                'meta' => hash('sha256', $meta['pixel_id']),
            ],
        ];
    }

    public static function matches(array $attributes, array $m): bool
    {
        $experiment = $m['experiment'] ?? null;
        if (! in_array($experiment, [null, 'e1', 'e2'], true)
            || ($experiment === null && array_key_exists('protocol_version', $m))) {
            return false;
        }
        $spec = self::spec($experiment);
        $width = count($spec['conditions']);
        $position = $m['schedule_position'] ?? null;
        $role = $m['collection_role'] ?? null;
        if (($m['experiment_family'] ?? null) !== 'comparative'
            || ! in_array($role, ['comparative_pilot', 'comparative_final'], true)
            || ! is_int($position) || $position < 1 || $position > $width * ($role === 'comparative_final' ? count($spec['round_shifts']) : 1)
            || ! is_string($m['collection_batch_id'] ?? null)
            || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$/D', $m['collection_batch_id'])
            || ! is_string($m['git_commit'] ?? null) || ! preg_match('/^[0-9a-f]{40}$/D', $m['git_commit'])
            || ($role === 'comparative_final' && ($m['git_dirty'] ?? null) !== false)) {
            return false;
        }

        $round = intdiv($position - 1, $width);
        $index = ($spec['first_round'][($position - 1) % $width] + $spec['round_shifts'][$round]) % $width;
        $label = array_keys($spec['conditions'])[$index];
        $condition = $spec['conditions'][$label];
        if ($experiment === 'e1') {
            $activation = $condition['blocking_mode'] === 'actual' ? $spec['fixed']['ubol_runtime_sha256'] : 'absent';
            if (($m['ubol_activation'] ?? null) !== $activation) return false;
        }
        $settings = $spec['fixed'] + array_intersect_key($condition, array_flip(['privacy_mode', 'consent_mode', 'javascript_enabled']));
        foreach ($settings as $key => $value) {
            if (($m[$key] ?? null) !== $value) {
                return false;
            }
        }

        return ($m['replication_index'] ?? null) === $round + 1
            && ($m['condition_label'] ?? null) === $label
            && ($m['provider'] ?? null) === $condition['provider']
            && $attributes['tracking_mode'] === $condition['tracking_mode']
            && $attributes['blocking_mode'] === $condition['blocking_mode']
            && $attributes['privacy_mode'] === $settings['privacy_mode'] && $attributes['consent_mode'] === $settings['consent_mode']
            && $attributes['browser'] === 'chromium' && $attributes['browser_version'] === $spec['fixed']['chromium_version'];
    }

    public static function admissible(array $attributes, array $metadata): bool
    {
        if (! self::matches($attributes, $metadata)) {
            return false;
        }

        try {
            $fingerprint = self::configuration($metadata['experiment'] ?? null)['fingerprint'];
        } catch (RuntimeException) {
            return false;
        }

        $batch = ExperimentRun::where('metadata->collection_batch_id', $metadata['collection_batch_id']);
        $first = (clone $batch)->oldest('id')->first();

        return ($metadata['configuration'] ?? null) === $fingerprint
            && (! $first || (($first->metadata['configuration'] ?? null) === $fingerprint
                && ($first->metadata['collection_role'] ?? null) === $metadata['collection_role']))
            && ! $batch->where('metadata->schedule_position', $metadata['schedule_position'])->exists();
    }
}
