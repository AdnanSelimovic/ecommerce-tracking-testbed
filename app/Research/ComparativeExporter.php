<?php

namespace App\Research;

use App\Models\ExperimentRun;
use App\Models\ServerTrackingDispatch;
use Illuminate\Support\Str;
use RuntimeException;

final class ComparativeExporter
{
    public function export(string $batch): array
    {
        $root = storage_path('app/research/collections');
        $dir = $root.'/'.$batch;
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/D', $batch)
            || ! is_dir($dir) || dirname(realpath($dir)) !== realpath($root) || is_link($dir)
            || is_file($dir.'/.collecting') || ! is_file($dir.'/manifest.json') || is_link($dir.'/manifest.json')) {
            throw new RuntimeException('Missing, active or unsafe batch.');
        }
        $raw = file_get_contents($dir.'/manifest.json');
        // Retain the object/list distinction (including empty traffic objects) for Node's checksum.
        $object = json_decode($raw, false, flags: JSON_THROW_ON_ERROR);
        $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $experiment = $manifest['fixed_conditions']['experiment'] ?? null;
        $spec = ComparativeProtocol::spec($experiment);
        $role = $manifest['collection_role'] ?? null;
        if (($manifest['batch_id'] ?? null) !== $batch || ($manifest['experiment_family'] ?? null) !== $spec['family']
            || ! in_array($role, ['comparative_pilot', 'comparative_final'], true)
            || ! is_array($manifest['runs'] ?? null) || ! array_is_list($manifest['runs'])) {
            throw new RuntimeException('Incompatible batch identity.');
        }
        $mode = $role === 'comparative_final' ? 'final' : 'pilot';
        $rounds = $mode === 'final' ? count($spec['round_shifts']) : 1;
        $expected = count($spec['conditions']) * $rounds;
        $errors = $incomplete = $warnings = $runs = $events = $attempts = [];
        unset($object->checksum);
        $compact = json_encode($object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        if (($manifest['checksum'] ?? null) !== hash('sha256', $compact)) $errors[] = 'manifest_checksum';

        $revision = $manifest['git_commit'] ?? '';
        if (! is_string($revision) || ! preg_match('/^[a-f0-9]{40}$/D', $revision)) {
            $revision = null;
            $errors[] = 'manifest_revision';
        }
        $fixed = $spec['fixed'];
        if (($manifest['protocol_version'] ?? null) !== $spec['version']
            || ($manifest['fixed_conditions'] ?? null) !== $fixed
            || ($manifest['playwright_version'] ?? null) !== $fixed['playwright_version']
            || ! is_bool($manifest['git_dirty'] ?? null) || ($mode === 'final' && $manifest['git_dirty'])
            || ! is_string($manifest['configuration'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $manifest['configuration'])) {
            $errors[] = 'manifest_configuration';
        }
        if (count($manifest['runs']) !== $expected) $errors[] = 'schedule_length';
        $base = ['batch_id' => $batch, 'mode' => $mode, 'experiment_family' => $spec['family'], 'collection_role' => $role];
        if ($experiment !== null) $base['experiment'] = $experiment;
        $all = ExperimentRun::where('metadata->collection_batch_id', $batch)->orderBy('id')->get();
        $selected = $all->filter(fn ($r) => ($r->metadata['experiment_family'] ?? null) === $spec['family']
            && ($r->metadata['collection_role'] ?? null) === $role);
        if ($selected->count() !== $all->count()) $errors[] = 'batch_contamination';
        $selected->load(['groundTruthEvents', 'browserTrackingObservations']);
        $dispatches = ServerTrackingDispatch::whereIn('experiment_run_id', $selected->modelKeys())
            ->with('attempts')->orderBy('id')->get()->groupBy('experiment_run_id');
        $index = $selected->keyBy('run_id');
        $duplicates = $selected->flatMap(fn ($r) => $r->groundTruthEvents->pluck('event_id'))->duplicatesStrict()->all();
        if ($duplicates) $errors[] = 'duplicate_event_uuid';
        $seen = [];
        $targets = [];
        $gap = false;
        $labels = array_keys($spec['conditions']);
        $width = count($labels);
        for ($i = 0; $i < $expected; $i++) {
            $slot = $manifest['runs'][$i] ?? [];
            $round = intdiv($i, $width);
            $label = $labels[($spec['first_round'][$i % $width] + $spec['round_shifts'][$round]) % $width];
            $design = ['schedule_position' => $i + 1, 'round' => $round + 1, 'replication_index' => $round + 1,
                'condition_label' => $label] + $spec['conditions'][$label];
            $problems = [];
            foreach ($design as $key => $value) {
                if (($slot[$key] ?? null) !== $value) $problems[] = 'schedule_mapping';
            }
            $state = $slot['status'] ?? 'missing';
            if (! in_array($state, ['planned', 'failed', 'attempting', 'completed'], true)) {
                $problems[] = 'slot_status';
                $state = 'missing';
            }
            $id = $slot['run_id'] ?? null;
            if ($state === 'planned' || $state === 'missing') {
                if ($id || isset($slot['browser']) || isset($slot['started_at'])) $problems[] = 'planned_with_evidence';
                foreach (array_unique($problems) as $p) $errors[] = ($i + 1).':'.$p;
                $gap = true;
                continue;
            }
            if ($gap) $problems[] = 'nonsequential_attempt';
            if ($state !== 'completed') $gap = true;
            if (! is_string($id) || ! Str::isUuid($id)) {
                if ($id !== null || $state === 'completed') $problems[] = 'missing_run_identity';
                $id = null;
            }
            $run = $id ? $index->get($id) : null;
            if ($id && ! $run) $problems[] = 'run_not_in_batch';
            if ($id && isset($seen[$id])) {
                $problems[] = 'duplicate_run_uuid';
                $run = null;
            }
            if ($run) {
                $seen[$id] = true;
                $m = $run->metadata;
                if (($m['experiment'] ?? null) !== $experiment || ! ComparativeProtocol::matches($run->getAttributes(), $m)
                    || $m['schedule_position'] !== $i + 1 || $m['condition_label'] !== $label
                    || $m['provider'] !== $design['provider']) $problems[] = 'run_mapping';
                foreach (['git_commit', 'git_dirty', 'node_version', 'configuration'] as $key) {
                    if (! isset($m[$key]) || $m[$key] !== ($manifest[$key] ?? null)) $problems[] = 'frozen_'.$key;
                }
                if ($duplicates && $run->groundTruthEvents->whereIn('event_id', $duplicates)->isNotEmpty()) {
                    $problems[] = 'duplicate_event_uuid';
                }
            }
            $identity = $base + $design + ['run_id' => $id];
            $evidence = new ComparativeEvidence($identity, $slot);
            $artifact = null;
            if ($run && $state === 'completed') {
                $artifact = $this->artifact($dir, $batch, $id, $slot);
                if ($artifact === null) $problems[] = 'artifact_mismatch';
            }
            $deliveries = $run ? $dispatches->get($run->id, collect())->all() : [];
            foreach ($deliveries as $d) {
                $provider = $design['provider'];
                $targets[$provider] ??= $d->target_id;
                if (blank($d->target_id) || $targets[$provider] !== $d->target_id) $problems[] = 'server_target_drift';
            }
            $metrics = $evidence->inspect($run, $deliveries, $artifact);
            if (! $run) {
                // An interrupted launch may never create a database record.
                $metrics = array_fill_keys(array_keys($metrics), null);
            }
            $problems = array_values(array_unique([...$problems, ...$evidence->errors]));
            $review = array_values(array_unique($evidence->warnings));
            $integrity = $problems ? 'invalid' : ($evidence->incomplete ? 'incomplete' : 'valid');
            foreach ($problems as $p) $errors[] = ($i + 1).':'.$p;
            foreach (array_unique($evidence->incomplete) as $p) $incomplete[] = ($i + 1).':'.$p;
            foreach ($review as $p) $warnings[] = ($i + 1).':'.$p;
            $runs[] = $identity + [
                'slot_status' => $state, 'integrity' => $integrity, 'errors' => $problems,
                'incomplete' => array_values(array_unique($evidence->incomplete)), 'review' => $review,
                'git_commit' => $revision, 'git_dirty' => is_bool($manifest['git_dirty'] ?? null) ? $manifest['git_dirty'] : null,
                'browser_version' => $fixed['chromium_version'],
            ] + array_diff_key($fixed, array_flip(['base_url', 'chromium_version'])) + $metrics;
            foreach ($evidence->events as $e) $events[] = $e + ['integrity' => $integrity];
            foreach ($evidence->attempts as $a) $attempts[] = $a + ['integrity' => $integrity];
        }

        if ($selected->count() !== count($seen)) $errors[] = 'unlisted_or_duplicate_database_run';
        if (count($runs) < $expected) $incomplete[] = 'unattempted_positions';
        $conditions = ComparativeMetrics::conditions($spec, $rounds, $runs, $events, $attempts);
        $included = array_sum(array_column($conditions, 'included_sessions'));
        $complete = $included === $expected && ! $incomplete;
        $valid = $complete && ! $errors;
        $validation = [
            'status' => $errors ? 'invalid' : ($complete ? 'valid' : 'incomplete'),
            'valid' => $valid, 'complete' => $complete, 'final_research_evidence' => $valid && $mode === 'final',
            'expected_sessions' => $expected, 'attempted_sessions' => count($runs), 'included_sessions' => $included,
            'expected_events' => $expected * count($spec['events']), 'event_count' => count($events),
            'expected_dispatches' => $rounds * count($spec['events']) * count(array_filter($spec['conditions'],
                ComparativeProtocol::expectsServer(...))),
            'dispatch_count' => array_sum(array_column($runs, 'server_dispatch_count')), 'attempt_count' => count($attempts),
            'integrity_errors' => $errors, 'incomplete_reasons' => $incomplete, 'diagnostic_warnings' => $warnings,
            'delivery_outcomes' => [
                'browser_without_response' => array_sum(array_column($conditions, 'browser_missing_count')),
                'failed_attempts' => array_sum(array_column($conditions, 'failed_attempt_count')),
                'failed_dispatches' => array_sum(array_column($conditions, 'failed_dispatch_count')),
            ],
        ];
        foreach ($conditions as &$row) {
            $row = $base + $row;
            if (! $valid) {
                foreach (array_keys($row) as $field) {
                    if (str_ends_with($field, '_delta_pp')) $row[$field] = null;
                }
            }
        }
        unset($row);
        $dataset = $base + ['git_commit' => $revision, 'protocol_version' => $spec['version'],
            'fixed_conditions' => array_diff_key($fixed, ['base_url' => true]),
            'validation' => $validation, 'runs' => $runs, 'events' => $events, 'attempts' => $attempts,
            'conditions' => $conditions];
        if (is_file($dir.'/.collecting') || file_get_contents($dir.'/manifest.json') !== $raw) {
            throw new RuntimeException('Collection changed during export.');
        }
        ComparativeFiles::write($dir, $dataset);

        return $validation;
    }

    private function artifact(string $dir, string $batch, string $id, array $slot): ?array
    {
        if (str_replace('\\', '/', $slot['artifact_directory'] ?? '') !== $batch.'/'.$id || is_link($dir.'/'.$id)) return null;
        $files = [];
        foreach (['browser-summary.json', 'browser-observations.json'] as $i => $name) {
            $path = $dir.'/'.$id.'/'.$name;
            if (! is_file($path) || is_link($path)) return null;
            $raw = file_get_contents($path);
            if (hash('sha256', $raw) !== ($slot['artifact_hashes'][$i] ?? null)) return null;
            $files[] = json_decode($raw, true);
        }

        return $files[0] === ($slot['browser'] ?? null) && is_array($files[1]) && array_is_list($files[1]) ? $files[1] : null;
    }
}
