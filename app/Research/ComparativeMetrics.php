<?php

namespace App\Research;

use LogicException;

final class ComparativeMetrics
{
    private static function ratio(int $n, int $d): ?float
    {
        return $d ? $n / $d : null;
    }

    /** One set membership per ground-truth UUID, regardless of retries and duplicate requests. */
    public static function coverage(array $events): array
    {
        $sets = [];
        foreach (['eligible', 'browser_response', 'strict_completion', 'server_expected', 'server_acknowledged'] as $flag) {
            $sets[] = array_fill_keys(array_column(array_filter($events, fn ($e) =>
                $e['event_id'] && ($flag === 'eligible' || $e[$flag] === true)), 'event_id'), true);
        }
        [$g, $b, $strict, $expected, $s] = $sets;
        $n = count($g);
        // Coverage is computed per run or per homogeneous condition. Keep all
        // ground truth, but never count prohibited tracking as a delivery failure.
        $mode = $events ? (reset($events)['browser_expectation'] ?? 'enabled') : 'enabled';
        $browserN = $mode === 'enabled' ? $n : 0;
        $consentedN = $mode === 'consent_denied' ? 0 : $n;
        $missing = $mode === 'enabled' ? $n - count($b) : 0;
        $combined = count($b + $s);
        $recovered = count(array_diff_key($s, $b));
        $overlap = count(array_intersect_key($b, $s));
        if (array_diff_key($strict, $b) || array_diff_key($s, $expected)
            || $combined > $n || $combined !== count($b) + $recovered || $overlap + $recovered !== count($s)) {
            throw new LogicException('Inconsistent comparative event membership.');
        }

        return [
            'ground_truth_count' => $n, 'browser_response_count' => count($b),
            'browser_coverage' => self::ratio(count($b), $browserN),
            'browser_missing_count' => $missing, 'browser_loss' => self::ratio($missing, $browserN),
            'strict_completion_count' => count($strict), 'strict_coverage' => self::ratio(count($strict), $browserN),
            'server_expected_count' => count($expected), 'server_ack_count' => count($s),
            'server_acceptance' => self::ratio(count($s), count($expected)),
            'combined_count' => $combined, 'combined_coverage' => self::ratio($combined, $consentedN),
            'server_only_count' => $recovered, 'recovery_rate' => self::ratio($recovered, $consentedN),
            'missing_recovered_rate' => $expected ? self::ratio($recovered, $missing) : null,
            'overlap_count' => $overlap, 'overlap_rate' => self::ratio($overlap, $consentedN),
        ];
    }

    private static function statistics(string $prefix, array $values, bool $sessions = false): array
    {
        $values = array_values(array_filter($values, 'is_numeric'));
        sort($values, SORT_NUMERIC);
        $n = count($values);
        $mean = $n ? array_sum($values) / $n : null;
        $result = [
            $prefix.'_n' => $n, $prefix.'_mean' => $mean,
            $prefix.'_min' => $values[0] ?? null, $prefix.'_max' => $values[$n - 1] ?? null,
        ];
        if ($sessions) {
            $result[$prefix.'_sample_sd'] = $n < 2 ? null
                : sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / ($n - 1));
            $result[$prefix.'_complete'] = count(array_filter($values, fn ($v) => $v == 1));
        } else {
            $result[$prefix.'_median'] = $n ? ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2 : null;
        }

        return $result;
    }

    public static function timing(array $attempts): array
    {
        $http = array_filter($attempts, fn ($a) =>
            in_array($a['attempt_outcome'], ['endpoint_accepted', 'http_error', 'provider_rejected', 'connection_error'], true));

        return self::statistics('http_ms', array_column($http, 'latency_ms'))
            + self::statistics('queue_seconds', array_column($attempts, 'queue_wait_seconds'));
    }

    public static function conditions(array $spec, int $rounds, array $runs, array $events, array $attempts): array
    {
        $rows = [];
        foreach ($spec['conditions'] as $label => $condition) {
            $all = array_filter($runs, fn ($r) => $r['condition_label'] === $label);
            $valid = array_filter($all, fn ($r) => $r['integrity'] === 'valid');
            $ids = array_fill_keys(array_column($valid, 'run_id'), true);
            $include = fn ($e) => isset($ids[$e['run_id']]);
            $members = array_filter($events, $include);
            $metrics = self::coverage($members);
            if ($metrics['ground_truth_count'] !== count($members)
                || $metrics['combined_count'] !== array_sum(array_column($members, 'combined'))
                || $metrics['server_only_count'] !== array_sum(array_column($members, 'server_only'))
                || $metrics['overlap_count'] !== array_sum(array_column($members, 'overlap'))) {
                throw new LogicException('Condition membership differs from event totals.');
            }
            $row = ['condition_label' => $label] + $condition + [
                'expected_sessions' => $rounds, 'attempted_sessions' => count($all),
                'included_sessions' => count($valid), 'complete' => count($valid) === $rounds && count($all) === $rounds,
            ] + $metrics + self::timing(array_filter($attempts, $include));
            $blocking = ($spec['fixed']['experiment'] ?? null) === 'e1'
                ? ['client_block_error_count', 'extension_suspected_count', 'network_failure_count', 'no_correlated_transport_count'] : [];
            foreach ([...$blocking, 'invocation_count', 'controlled_block_count', 'unmatched_count', 'duplicate_count',
                'server_dispatch_count', 'attempt_count', 'retry_count', 'failed_attempt_count', 'failed_dispatch_count',
                'sdk_diagnostic_count', 'provider_message_count', 'message_count_observations', 'unexpected_request_count'] as $key) {
                $values = array_filter(array_column($valid, $key), 'is_int');
                $row[$key] = $values ? array_sum($values) : null;
            }
            foreach (['browser_coverage', 'strict_coverage', 'combined_coverage', 'server_acceptance'] as $metric) {
                $row += self::statistics('session_'.$metric, array_column($valid, $metric), true);
            }
            $rows[$label] = $row;
        }

        // Treat E2 privacy/consent as a single factor. Multi-level factors
        // have one explicit normal reference, never a last-matching peer.
        $expanded = $spec['version'] === 2;
        $axes = ($spec['fixed']['experiment'] ?? null) === 'e2'
            ? ['tracking_mode', 'privacy_condition', 'provider'] : ['tracking_mode', 'blocking_mode', 'provider'];
        $design = array_map(fn ($cell) => $cell + ['privacy_condition' => ($cell['javascript_enabled'] ?? true)
            ? ($cell['consent_mode'] ?? 'full') : 'javascript_disabled'], $spec['conditions']);
        $references = ['blocking_mode' => 'none', 'privacy_condition' => 'full'];
        foreach ($design as $label => $condition) {
            foreach ($axes as $axis) {
                $rows[$label][$axis.'_reference'] = null;
                $metrics = ['browser_coverage', 'strict_coverage', 'combined_coverage', 'server_acceptance'];
                foreach ($metrics as $metric) $rows[$label][$axis.'_'.$metric.'_delta_pp'] = null;
                foreach ($design as $peer => $other) {
                    if ($expanded && isset($references[$axis]) && $other[$axis] !== $references[$axis]) continue;
                    $differences = array_filter($axes, fn ($key) => $condition[$key] !== $other[$key]);
                    if (array_values($differences) !== [$axis]) continue;
                    $rows[$label][$axis.'_reference'] = $peer;
                    foreach ($metrics as $metric) {
                        $a = $rows[$label][$metric];
                        $b = $rows[$peer][$metric];
                        $rows[$label][$axis.'_'.$metric.'_delta_pp'] =
                            $rows[$label]['complete'] && $rows[$peer]['complete'] && $a !== null && $b !== null
                                ? 100 * ($a - $b) : null;
                    }
                }
            }
        }

        return array_values($rows);
    }
}
