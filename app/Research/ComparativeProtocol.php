<?php

namespace App\Research;

use App\Models\ExperimentRun;
use App\Models\Product;
use RuntimeException;

final class ComparativeProtocol
{
    public static function spec(): array
    {
        static $spec;

        return $spec ??= json_decode(file_get_contents(base_path('experiment-runner/comparative-protocol.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function queue(ExperimentRun $run): string
    {
        return 'comparative-'.$run->run_id;
    }

    // Only the opaque fingerprint and public destination digests leave PHP.
    public static function configuration(): array
    {
        $ga = config('tracking.ga4');
        $meta = config('tracking.meta');
        $fixed = self::spec()['fixed'];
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
        $values = [self::spec(), $ga, $meta, $queue, $product->id, $product->name,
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
        $spec = self::spec();
        $position = $m['schedule_position'] ?? null;
        $role = $m['collection_role'] ?? null;
        if (($m['experiment_family'] ?? null) !== 'comparative'
            || ! in_array($role, ['comparative_pilot', 'comparative_final'], true)
            || ! is_int($position) || $position < 1 || $position > ($role === 'comparative_final' ? 80 : 8)
            || ! is_string($m['collection_batch_id'] ?? null)
            || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$/D', $m['collection_batch_id'])
            || ! is_string($m['git_commit'] ?? null) || ! preg_match('/^[0-9a-f]{40}$/D', $m['git_commit'])
            || ($role === 'comparative_final' && ($m['git_dirty'] ?? null) !== false)) {
            return false;
        }

        $round = intdiv($position - 1, 8);
        $index = ($spec['first_round'][($position - 1) % 8] + $spec['round_shifts'][$round]) % 8;
        $label = array_keys($spec['conditions'])[$index];
        $condition = $spec['conditions'][$label];
        foreach ($spec['fixed'] as $key => $value) {
            if (($m[$key] ?? null) !== $value) {
                return false;
            }
        }

        return ($m['replication_index'] ?? null) === $round + 1
            && ($m['condition_label'] ?? null) === $label
            && ($m['provider'] ?? null) === $condition['provider']
            && $attributes['tracking_mode'] === $condition['tracking_mode']
            && $attributes['blocking_mode'] === $condition['blocking_mode']
            && $attributes['privacy_mode'] === 'standard' && $attributes['consent_mode'] === 'full'
            && $attributes['browser'] === 'chromium' && $attributes['browser_version'] === $spec['fixed']['chromium_version'];
    }

    public static function admissible(array $attributes, array $metadata): bool
    {
        if (! self::matches($attributes, $metadata)) {
            return false;
        }

        try {
            $fingerprint = self::configuration()['fingerprint'];
        } catch (RuntimeException) {
            return false;
        }

        return ($metadata['configuration'] ?? null) === $fingerprint
            && ! ExperimentRun::where('metadata->collection_batch_id', $metadata['collection_batch_id'])
                ->where('metadata->schedule_position', $metadata['schedule_position'])->exists();
    }
}
