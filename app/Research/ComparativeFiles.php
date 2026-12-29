<?php

namespace App\Research;

use RuntimeException;

final class ComparativeFiles
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    private const ID = 'batch_id mode experiment_family collection_role schedule_position round replication_index condition_label provider tracking_mode blocking_mode run_id';

    public static function write(string $directory, array $data): void
    {
        $files = [
            'dataset.json' => json_encode($data, self::JSON | JSON_PRETTY_PRINT)."\n",
            'validation-report.json' => json_encode(array_intersect_key($data, array_flip(['batch_id', 'mode', 'git_commit', 'experiment']))
                + $data['validation'], self::JSON | JSON_PRETTY_PRINT)."\n",
            'summary.md' => self::summary($data),
        ];
        foreach (['runs', 'events', 'attempts', 'conditions'] as $table) {
            $files[$table.'.csv'] = self::csv($table, $data[$table], $data['validation'], $data['experiment'] ?? null);
        }

        // Publish a whole directory. An identical repeat is a no-op. Preserve other exports.
        $target = $directory.'/export';
        if (file_exists($target) || is_link($target)) {
            foreach ($files as $name => $contents) {
                $path = $target.'/'.$name;
                if (is_link($target) || is_link($path) || ! is_file($path) || file_get_contents($path) !== $contents) {
                    throw new RuntimeException('Export already exists with different contents.');
                }
            }
            return;
        }
        $stage = $directory.'/.export-'.bin2hex(random_bytes(8));
        if (! mkdir($stage, 0700)) throw new RuntimeException('Cannot stage export.');
        foreach ($files as $name => $contents) {
            if (file_put_contents($stage.'/'.$name, $contents) !== strlen($contents)) {
                throw new RuntimeException('Incomplete export write.');
            }
        }
        if (! rename($stage, $target)) throw new RuntimeException('Cannot publish export.');
    }

    private static function csv(string $table, array $rows, array $validation, ?string $experiment): string
    {
        $file = fopen('php://temp', 'w+b');
        $header = $rows ? array_keys($rows[0]) : self::emptyHeader($table, $experiment);
        fputcsv($file, [...$header, 'dataset_status', 'final_research_evidence'], ',', '"', '', "\n");
        foreach ($rows as $row) {
            $values = [];
            foreach ($header as $field) {
                $value = $row[$field];
                $values[] = match (true) {
                    is_bool($value) => (int) $value,
                    is_array($value), is_float($value) => json_encode($value, self::JSON),
                    default => $value,
                };
            }
            fputcsv($file, [...$values, $validation['status'], (int) $validation['final_research_evidence']], ',', '"', '', "\n");
        }
        rewind($file);
        $csv = stream_get_contents($file);
        fclose($file);

        return $csv;
    }

    private static function emptyHeader(string $table, ?string $experiment): array
    {
        $spec = ComparativeProtocol::spec($experiment);
        $id = self::ID;
        if ($experiment) {
            $id = 'batch_id mode experiment_family collection_role experiment schedule_position round replication_index condition_label '
                .implode(' ', array_keys(reset($spec['conditions']))).' run_id';
        }
        if ($table === 'runs') {
            $fixed = array_diff_key($spec['fixed'], array_flip(['base_url', 'chromium_version', 'experiment']));
            return [
                ...explode(' ', $id.' slot_status integrity errors incomplete review git_commit git_dirty browser_version'),
                ...array_keys($fixed + ComparativeMetrics::coverage([]) + ComparativeMetrics::timing([])),
                ...($experiment === 'e1' ? ['client_block_error_count', 'extension_suspected_count', 'network_failure_count', 'no_correlated_transport_count'] : []),
                ...explode(' ', 'run_status started_at finished_at invocation_count controlled_block_count loader_block_count unmatched_count unmatched_transports duplicate_count server_dispatch_count attempt_count retry_count failed_attempt_count failed_dispatch_count message_count_observations provider_message_count sdk_diagnostic_count unexpected_request_count'),
            ];
        }
        $fields = $table === 'events'
            ? 'occurred_at invocation_count transport_count duplicate_count exact_uuid_count verified_destination_count qualifying_count browser_transports browser_http_status browser_outcome destination_matches browser_response strict_completion controlled_block_count server_expected combined server_only overlap server_status server_http_status server_acknowledged attempt_count retry_count queue_wait_seconds last_attempt_ms total_attempt_ms provider_message_count'
            : 'attempt_number attempt_outcome started_at finished_at http_status latency_ms queue_wait_seconds acknowledged message_count events_received failure_category';

        return explode(' ', $id.' event_id event_name provider_event_name '.$fields.' integrity');
    }

    private static function summary(array $data): string
    {
        $v = $data['validation'];
        $fixed = $data['fixed_conditions'];
        $status = ! $v['valid'] ? 'DIAGNOSTIC ONLY · '.strtoupper($v['status'])
            : ($data['mode'] === 'pilot' ? 'VALID PILOT · engineering evidence only' : 'VALID FINAL COLLECTION');
        $fmt = fn ($x) => $x === null ? '—' : number_format($x, 2, '.', '');
        $pct = fn ($x) => $x === null ? '—' : $fmt(100 * $x).'%';
        $settings = ($data['experiment'] ?? null) === 'e2'
            ? 'consent and JavaScript per condition' : 'full synthetic consent, standard privacy, JavaScript enabled';
        $lines = [
            '# Comparative tracking · '.$data['batch_id'], '', '**'.$status.'**', '',
            'Mode '.$data['mode'].' · Git '.($data['git_commit'] ?? 'unverified').' · Protocol '.$data['protocol_version'],
            '',
            "Sessions attempted {$v['attempted_sessions']}/{$v['expected_sessions']}, included {$v['included_sessions']}. Ground truth {$v['event_count']}/{$v['expected_events']}. Dispatches {$v['dispatch_count']}/{$v['expected_dispatches']}, attempts {$v['attempt_count']}.",
            '',
            "Protocol settings include headed Chromium {$fixed['chromium_version']}, Playwright {$fixed['playwright_version']}, {$settings}, routing enabled, service workers blocked and {$fixed['observation_window_ms']} ms per action. One {$fixed['product_slug']} at EUR ".$fmt($fixed['value_minor'] / 100).'.',
            '',
            '## Event coverage', '',
            'Only locally valid sessions enter these descriptive totals. A dash indicates an unavailable or inapplicable value. Recovery and overlap count distinct events.',
            '',
            '| Arm | Provider | Tracking | Blocking | Included / planned | Events | Browser | Strict | Server | Combined | Recovered | Overlap |',
            '|---|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|',
        ];
        foreach ($data['conditions'] as $r) {
            $label = $r['condition_label'];
            if (isset($r['consent_mode'])) {
                $label .= ' ('.$r['consent_mode'].', JS '.($r['javascript_enabled'] ? 'on' : 'off').')';
            }
            $lines[] = '| '.implode(' | ', [$label, $r['provider'], $r['tracking_mode'], $r['blocking_mode'],
                $r['included_sessions'].' / '.$r['expected_sessions'], $r['ground_truth_count'], $pct($r['browser_coverage']),
                $pct($r['strict_coverage']), $pct($r['server_acceptance']), $pct($r['combined_coverage']),
                $r['server_only_count'], $r['overlap_count']]).' |';
        }
        if (($data['experiment'] ?? null) === 'e1') {
            $lines[] = "\nFresh temporary persistent profiles for all sessions. Actual blocking uses uBlock Origin Lite {$fixed['ubol_version']} in Optimal mode with the pinned default lists. Archive SHA-256 {$fixed['ubol_sha256']}.";
            $lines[] = 'Suspected extension blocks count observed client-block errors in extension sessions, including loaders. They do not establish rule attribution. Events without a correlated transport are counted separately and may overlap these observations.';
        }
        if (($data['experiment'] ?? null) === 'e2') {
            $lines[] = "\nBrowser losses exclude consent suppression and disabled JavaScript. Combined coverage uses consented ground truth including JavaScript-disabled sessions. Server-only counts include those sessions.";
        }
        $lines[] = "\n## Server timing and session consistency\n";
        $lines[] = 'HTTP durations include timed initial and retry attempts, including failures. Queue wait is measured once per dispatch. Session variation uses the sample standard deviation in percentage points.';
        $lines[] = "\n| Arm | HTTP n | Mean ms | Median ms | Min ms | Max ms | Mean queue s | Retries | Combined session mean | SD pp | Complete sessions |";
        $lines[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|';
        foreach ($data['conditions'] as $r) {
            $sd = $r['session_combined_coverage_sample_sd'];
            $lines[] = '| '.implode(' | ', [$r['condition_label'], $r['http_ms_n'], $fmt($r['http_ms_mean']),
                $fmt($r['http_ms_median']), $fmt($r['http_ms_min']), $fmt($r['http_ms_max']),
                $fmt($r['queue_seconds_mean']), $r['retry_count'] ?? '—', $pct($r['session_combined_coverage_mean']),
                $sd === null ? '—' : $fmt(100 * $sd), $r['session_combined_coverage_complete']]).' |';
        }
        $total = fn ($key) => array_sum(array_column($data['conditions'], $key));
        $lines[] = "\n## Evidence review\n";
        $lines[] = sprintf('Included sessions had %d events without a qualifying response, %d duplicate transports, %d unmatched transports, %d failed attempts and %d failed dispatches.',
            $total('browser_missing_count'), $total('duplicate_count'), $total('unmatched_count'), $total('failed_attempt_count'), $total('failed_dispatch_count'));
        $lines[] = sprintf('Recorded %d SDK diagnostics and %d provider messages in %d attempts with message counts.',
            $total('sdk_diagnostic_count'), $total('provider_message_count'), $total('message_count_observations'));
        foreach (['integrity_errors', 'incomplete_reasons', 'diagnostic_warnings'] as $key) {
            $counts = array_count_values(array_map(fn ($s) => preg_replace('/^\d+:/', '', $s), $v[$key]));
            $notes = [];
            foreach ($counts as $name => $n) $notes[] = $name.' ('.$n.')';
            $lines[] = "\n- ".ucfirst(str_replace('_', ' ', $key)).' — '.($notes ? implode(', ', $notes) : 'none');
        }
        $lines[] = "\nBrowser responses and server endpoint acknowledgments do not establish final analytics reporting, attribution, customer matching or platform deduplication. Overlap means both channels supplied qualifying evidence for one UUID. Controlled blocking and loopback matching limit generalization. The session is the replication unit.";

        return implode("\n", $lines)."\n";
    }
}
