<?php

namespace App\Research;

use App\Models\ExperimentRun;
use App\Models\ServerTrackingDispatch;
use App\Tracking\Ga4ServerPayloadFactory;
use Illuminate\Support\Str;

/** Reconcile one position against persisted evidence. Never export arbitrary provider text. */
final class ComparativeEvidence
{
    public array $errors = [];
    public array $incomplete = [];
    public array $warnings = [];
    public array $events = [];
    public array $attempts = [];

    private const LIFECYCLES = ['finished', 'response_received_aborted', 'failed', 'blocked_by_client', 'pending_at_cutoff'];
    private const OUTCOMES = ['endpoint_accepted', 'http_error', 'connection_error', 'provider_rejected', 'invalid_payload', 'processing'];
    private const OBSERVATION_FIELDS = [
        'layer', 'provider', 'resource_kind', 'canonical_event_name', 'provider_event_name',
        'outcome', 'correlation_method', 'request_method', 'request_host', 'request_path',
        'request_fingerprint', 'observed_at', 'finished_at', 'duration_ms', 'response_status',
        'failure_text', 'metadata', 'ground_truth_event_id',
    ];

    public function __construct(private array $identity, private array $slot) {}

    public function inspect(?ExperimentRun $run, array $dispatches, ?array $artifact): array
    {
        $spec = ComparativeProtocol::spec();
        $ground = $run?->groundTruthEvents->sortBy('id')->values() ?? collect();
        $obs = $run?->browserTrackingObservations->sortBy('id')->values() ?? collect();
        $ids = $ground->pluck('event_id', 'id');
        $completed = ($this->slot['status'] ?? null) === 'completed';
        $browser = $this->slot['browser'] ?? [];
        $server = $this->slot['server'] ?? [];
        $audit = $browser['audit'] ?? [];
        $traffic = $audit['traffic'] ?? [];
        $provider = $this->identity['provider'];
        $serverExpected = ComparativeProtocol::expectsServer($this->identity);
        $browserMode = $this->identity['browser_expectation'] ?? 'enabled';
        $browserExpected = $browserMode === 'enabled';
        $controlled = $this->identity['blocking_mode'] === 'controlled';
        $network = $obs->where('layer', 'network');
        $transports = $network->where('resource_kind', 'event_transport');
        $unmatched = $transports->whereNull('ground_truth_event_id');
        $blocked = $network->where('outcome', 'blocked_by_client');
        $e1 = ($this->identity['experiment'] ?? null) === 'e1';
        $extension = $this->identity['blocking_mode'] === 'actual';
        $clientErrors = $network->filter(fn ($o) => $o->outcome === 'failed'
            && $o->failure_text === 'net::ERR_BLOCKED_BY_CLIENT' && $o->response_status === null)->keyBy('id');
        $beforeRoute = 0;
        if ($e1) {
            $activation = $extension ? ComparativeProtocol::spec('e1')['fixed']['ubol_runtime_sha256'] : 'absent';
            if ($completed && (($audit['profile_checks'] ?? null) !== 5
                || ($audit['ubol_activation'] ?? null) !== $activation)) {
                $this->errors[] = 'browser_profile';
            }
            foreach ($network as $o) {
                $marked = ($o->metadata['blocking_mode'] ?? null) === 'actual';
                if ($marked !== ($extension && $clientErrors->has($o->id))) {
                    $this->errors[] = 'extension_evidence';
                }
                if (! $marked) continue;
                if (! is_bool($o->metadata['before_route'] ?? null) || isset($o->metadata['policy_decision'])) {
                    $this->errors[] = 'extension_evidence';
                }
                if (($o->metadata['before_route'] ?? null) === true) $beforeRoute++;
            }
        }
        $names = $ground->map(fn ($e) => $e->getRawOriginal('event_name'))->all();
        $status = $run?->getRawOriginal('status');
        if (! $completed || $status !== 'completed') {
            $this->incomplete[] = 'unfinished_session';
        }
        if ($completed && $status !== 'completed') {
            $this->errors[] = 'completion_mismatch';
        }
        if ($names !== array_slice(array_keys($spec['events']), 0, count($names))
            || ($completed && $names !== array_keys($spec['events']))) {
            $this->errors[] = 'canonical_sequence';
        }
        if ($completed && (($browser['issues'] ?? null) !== [] || ($audit['page_checks'] ?? null) !== count($spec['events'])
            || ($audit['routed_documents'] ?? 0) < count($spec['events'])
            || ($audit['routed_tracker'] ?? null) !== $network->count() - $beforeRoute
            || ($traffic['tracker'] ?? 0) !== $network->count() || ($audit['policy_errors'] ?? -1) !== 0
            || ($audit['bad_config'] ?? -1) !== 0 || ! empty($traffic['wrong_config']))) {
            $this->errors[] = 'browser_apparatus';
        }
        if (! $browserExpected && ($obs->isNotEmpty() || array_filter($traffic))) {
            $this->errors[] = $browserMode === 'consent_denied' ? 'browser_consent_violation' : 'javascript_disabled_activity';
        }
        if (! empty($traffic['foreign']) || $obs->contains(fn ($o) => $o->provider !== $provider)
            || ($provider !== 'meta' && (! empty($traffic['meta_sdk_diagnostic']) || ! empty($traffic['meta_config'])))) {
            $this->errors[] = 'foreign_browser_provider';
        }
        if ($network->contains(fn ($o) => $controlled
            ? $o->outcome !== 'blocked_by_client' || ($o->metadata['policy_decision'] ?? null) !== 'block' || $o->response_status !== null
            : $o->outcome === 'blocked_by_client')) {
            $this->errors[] = 'routing_policy';
        }
        if ($obs->contains(fn ($o) => $o->ground_truth_event_id !== null && ! $ids->has($o->ground_truth_event_id))
            || $obs->contains(fn ($o) => ! in_array($o->layer, ['js_invocation', 'network'], true)
                || ! in_array($o->resource_kind, ['event_transport', 'script'], true))) {
            $this->errors[] = 'browser_relationship';
        }
        if ($network->contains(fn ($o) => ! in_array($o->outcome, self::LIFECYCLES, true))) {
            $this->warnings[] = 'unrecognized_lifecycle';
        }
        if ($network->contains(fn ($o) => ($o->response_status !== null && ($o->response_status < 100 || $o->response_status > 599))
            || ($o->outcome === 'response_received_aborted' && $o->response_status === null))) {
            $this->errors[] = 'response_lifecycle';
        }
        foreach (['meta_sdk_diagnostic', 'unexpected'] as $key) {
            if (! empty($traffic[$key])) {
                $this->warnings[] = $key;
            }
        }
        if (! empty($audit['page_errors'])) $this->warnings[] = 'page_errors';
        if ($controlled && ! $network->count()) $this->warnings[] = 'no_blocking_opportunity';
        if ($unmatched->count()) $this->warnings[] = 'unmatched_transport';
        if ($network->contains('outcome', 'pending_at_cutoff')) $this->warnings[] = 'pending_at_cutoff';
        if ($artifact !== null) {
            if (count($artifact) !== $obs->count()) $this->errors[] = 'artifact_count';
            $persisted = [];
            foreach ($obs as $o) {
                $row = $o->attributesToArray();
                $row['ground_truth_event_id'] = $ids->get($o->ground_truth_event_id);
                $persisted[] = $row;
            }
            $expected = self::observationGroups($artifact);
            $actual = self::observationGroups($persisted);
            if (array_map('count', $expected) !== array_map('count', $actual)) {
                $this->errors[] = 'artifact_observation';
            } elseif ($expected !== $actual) {
                $this->errors[] = 'artifact_identity';
            }
        }

        $byEvent = collect($dispatches)->groupBy('ground_truth_event_id');
        if (! $serverExpected && ($dispatches || ! empty($server['dispatches']) || ! empty($server['worker_started_at']))) {
            $this->errors[] = ($this->identity['server_expectation'] ?? '') === 'consent_denied'
                ? 'server_consent_violation' : 'unexpected_dispatch';
        }
        foreach ($dispatches as $d) {
            if ($d->provider !== $provider || ! $ids->has($d->ground_truth_event_id) || ! $serverExpected) {
                $this->errors[] = 'dispatch_relationship';
            }
        }
        if ($serverExpected && count($dispatches) !== $ground->count()) {
            $this->incomplete[] = 'missing_dispatch';
            if ($completed) $this->errors[] = 'dispatch_count';
        }
        if (! empty($server['remaining_jobs'])) $this->incomplete[] = 'outstanding_jobs';
        if ($completed && (($server['remaining_jobs'] ?? null) !== 0 || ! empty($server['issue'])
            || count($server['dispatches'] ?? []) !== count($dispatches)
            || count($browser['events'] ?? []) !== $ground->count()
            || ($browser['unmatched'] ?? null) !== $unmatched->count())) {
            $this->errors[] = 'manifest_totals';
        }

        $productIds = [];
        foreach ($ground as $i => $event) {
            $name = $names[$i];
            $items = $event->payload['items'] ?? [];
            $productIds[] = $event->product_id ?? $items[0]['product_id'] ?? null;
            if ($event->quantity !== $spec['fixed']['quantity'] || $event->currency !== $spec['fixed']['currency']
                || $event->value_minor !== $spec['fixed']['value_minor']
                || ($event->product_id === null && (count($items) !== 1 || ($items[0]['quantity'] ?? null) !== 1))
                || (isset($event->payload['product_slug']) && $event->payload['product_slug'] !== $spec['fixed']['product_slug'])) {
                $this->errors[] = 'product_configuration';
            }
            if (! Str::isUuid($event->event_id) || ! isset($spec['events'][$name])) {
                $this->errors[] = 'event_identity';
                continue;
            }
            $mapped = $provider === 'meta' ? $spec['events'][$name] : $name;
            $key = $this->identity + ['event_id' => $event->event_id, 'event_name' => $name, 'provider_event_name' => $mapped];
            $calls = $obs->where('ground_truth_event_id', $event->id)->where('layer', 'js_invocation')
                ->where('resource_kind', 'event_transport')->where('provider', $provider)->where('provider_event_name', $mapped);
            $requests = $transports->where('ground_truth_event_id', $event->id)->values();
            $verified = $requests->filter(fn ($o) => $o->provider === $provider && $o->provider_event_name === $mapped
                && $o->correlation_method === 'embedded_event_uuid' && ($o->metadata['destination_matches'] ?? null) === true);
            $qualified = $verified->filter(fn ($o) => in_array($o->outcome, ['finished', 'response_received_aborted'], true)
                && $o->response_status >= 200 && $o->response_status < 300);
            $b = $qualified->isNotEmpty();
            $strict = $qualified->contains('outcome', 'finished');
            $snapshot = ['event_id' => $event->event_id, 'event_name' => $name, 'invocations' => $calls->count(),
                'correlated' => $requests->count(), 'qualifying' => $qualified->count(), 'response' => $b, 'strict' => $strict];
            if ($completed && ($browser['events'][$i] ?? null) !== $snapshot) $this->errors[] = 'browser_snapshot';
            if ($verified->count() !== $requests->count()) $this->warnings[] = 'transport_identity';
            if ($browserExpected && $calls->count() !== 1) $this->warnings[] = 'invocation_count';
            if ($requests->count() > 1) $this->warnings[] = 'duplicate_transport';

            $group = $byEvent->get($event->id, collect());
            if ($group->count() > 1) $this->errors[] = 'duplicate_dispatch';
            $dispatch = $group->first();
            $delivery = $this->delivery($key, $dispatch, $completed ? ($server['dispatches'][$i] ?? []) : null);
            $s = $delivery['server_acknowledged'] === true;
            $evidence = $requests->map(fn ($o) => $this->transport($o, $mapped))->all();
            $single = count($evidence) === 1 ? $evidence[0] : null;
            if ($e1) {
                foreach ($evidence as $j => &$transport) {
                    $transport['client_block_error'] = $clientErrors->has($requests[$j]->id);
                    $transport['extension_suspected'] = $extension && $transport['client_block_error'];
                }
                unset($transport);
            }
            $this->events[] = $key + [
                'occurred_at' => $event->occurred_at?->toISOString(), 'invocation_count' => $calls->count(),
                'transport_count' => count($evidence), 'duplicate_count' => max(0, count($evidence) - 1),
                'exact_uuid_count' => $requests->where('correlation_method', 'embedded_event_uuid')->count(),
                'verified_destination_count' => $requests->filter(fn ($o) => ($o->metadata['destination_matches'] ?? null) === true)->count(),
                'qualifying_count' => $qualified->count(), 'browser_transports' => $evidence,
                'browser_http_status' => $single['http_status'] ?? null, 'browser_outcome' => $single['outcome'] ?? null,
                'destination_matches' => $single['destination_matches'] ?? null,
                'browser_response' => $b, 'strict_completion' => $strict,
                'controlled_block_count' => $requests->where('outcome', 'blocked_by_client')->count(),
                'server_expected' => $serverExpected, 'combined' => $b || $s, 'server_only' => $s && ! $b, 'overlap' => $b && $s,
            ] + $delivery;
        }
        if ($productIds && (count(array_unique($productIds)) !== 1 || ! $productIds[0])) $this->errors[] = 'product_identity';

        $messages = array_filter(array_column($this->attempts, 'message_count'), 'is_int');
        if (array_sum($messages)) $this->warnings[] = 'provider_advisory';
        $coverage = ComparativeMetrics::coverage($this->events);
        if ($coverage['browser_missing_count'] && ! $controlled && ! $extension) $this->warnings[] = 'unblocked_response_gap';

        $blocking = $e1 ? [
            'client_block_error_count' => $clientErrors->count(),
            'extension_suspected_count' => $extension ? $clientErrors->count() : 0,
            'network_failure_count' => $network->where('outcome', 'failed')->count() - $clientErrors->count(),
            'no_correlated_transport_count' => count(array_filter($this->events, fn ($e) => ! $e['transport_count'])),
        ] : [];

        return $coverage + ComparativeMetrics::timing($this->attempts) + $blocking + [
            'run_status' => in_array($status, ['pending','running','completed','failed','cancelled'], true) ? $status : null,
            'started_at' => $run?->started_at?->toISOString(), 'finished_at' => $run?->finished_at?->toISOString(),
            'invocation_count' => $obs->where('layer', 'js_invocation')->where('resource_kind', 'event_transport')->count(),
            'controlled_block_count' => $blocked->count(), 'loader_block_count' => $blocked->where('resource_kind', 'script')->count(),
            'unmatched_count' => $unmatched->count(), 'unmatched_transports' => $unmatched->map(fn ($o) => $this->transport($o, null))->values()->all(),
            'duplicate_count' => array_sum(array_column($this->events, 'duplicate_count')),
            'server_dispatch_count' => count($dispatches), 'attempt_count' => count($this->attempts),
            'retry_count' => array_sum(array_column($this->events, 'retry_count')),
            'failed_attempt_count' => count(array_filter($this->attempts, fn ($a) => $a['acknowledged'] === false)),
            'failed_dispatch_count' => count(array_filter($this->events, fn ($e) => $e['server_status'] === 'failed')),
            'message_count_observations' => count($messages), 'provider_message_count' => $messages ? array_sum($messages) : null,
            'sdk_diagnostic_count' => $audit ? (int) ($traffic['meta_sdk_diagnostic'] ?? 0) : null,
            'unexpected_request_count' => $audit ? (int) ($traffic['unexpected'] ?? 0) : null,
        ];
    }

    /**
     * Laravel wildcard validation can reorder rows before insertion. Group by the
     * complete typed evidence and retain every UUID/destination pair in its group.
     * Serialized keys stay in memory and are never logged or deserialized.
     */
    private static function observationGroups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $fields = [];
            foreach (self::OBSERVATION_FIELDS as $field) {
                $fields[$field] = $row[$field] ?? null;
            }
            // Both SQL timestamp columns persist whole seconds. Duration stays in ms.
            foreach (['observed_at', 'finished_at'] as $field) {
                if (is_string($fields[$field])) {
                    $fields[$field] = preg_replace('/\.\d{1,6}Z$/D', 'Z', $fields[$field]);
                }
            }
            $identity = [$fields['ground_truth_event_id'], $fields['metadata']['destination_matches'] ?? null];
            unset($fields['ground_truth_event_id'], $fields['metadata']['destination_matches']);
            if (is_array($fields['metadata'])) {
                ksort($fields['metadata'], SORT_STRING);
            }
            $groups[serialize($fields)][] = serialize($identity);
        }
        ksort($groups, SORT_STRING);
        foreach ($groups as &$identities) sort($identities, SORT_STRING);

        return $groups;
    }

    private function transport($row, ?string $name): array
    {
        $destination = $row->metadata['destination_matches'] ?? null;

        return [
            'outcome' => in_array($row->outcome, self::LIFECYCLES, true) ? $row->outcome : 'unknown',
            'http_status' => $row->response_status, 'duration_ms' => $row->duration_ms,
            'exact_uuid' => $row->correlation_method === 'embedded_event_uuid',
            'name_matches' => $name === null ? null : $row->provider_event_name === $name,
            'destination_matches' => is_bool($destination) ? $destination : null,
        ];
    }

    private function delivery(array $key, ?ServerTrackingDispatch $d, ?array $snapshot): array
    {
        $status = $d?->getRawOriginal('status');
        $history = $d?->attempts->sortBy('attempt_number')->values() ?? collect();
        $wait = $d?->first_attempted_at ? $d->first_attempted_at->timestamp - $d->queued_at->timestamp : null;
        $meta = $key['provider'] === 'meta';
        $messages = $latencies = $records = [];
        $accepted = null;
        $previous = null;
        foreach ($history as $i => $a) {
            $outcome = in_array($a->outcome, self::OUTCOMES, true) ? $a->outcome : 'unknown';
            $received = $a->response_payload['events_received'] ?? null;
            $message = $a->response_payload['message_count'] ?? null;
            if ($message !== null && (! is_int($message) || $message < 0)) {
                $this->errors[] = 'message_count';
                $message = null;
            }
            if ($message !== null) $messages[] = $message;
            if ($a->latency_ms !== null) $latencies[] = $a->latency_ms;
            $success = $a->http_status >= 200 && $a->http_status < 300
                && (! $meta || ($received === 1 && ! isset($a->response_payload['error'])));
            if (($outcome === 'endpoint_accepted') !== $success || $outcome === 'unknown'
                || $a->attempt_number !== $i + 1 || $wait < 0 || ($i === 0 && $a->started_at != $d->first_attempted_at)
                || ($a->finished_at && $a->finished_at < $a->started_at)
                || ($i && (! in_array($previous->outcome, ['http_error', 'connection_error'], true)
                    || ! $previous->finished_at || $previous->finished_at > $a->started_at))) {
                $this->errors[] = 'attempt_history';
            }
            if ($outcome === 'processing' || ! $a->finished_at) $this->incomplete[] = 'unfinished_attempt';
            if ($outcome === 'invalid_payload') $this->errors[] = 'invalid_payload';
            $accepted = $outcome === 'processing' ? null : ($success && $outcome === 'endpoint_accepted');
            $records[] = [
                'number' => $a->attempt_number, 'started_at' => $a->started_at->toISOString(),
                'finished_at' => $a->finished_at?->toISOString(), 'latency_ms' => $a->latency_ms,
                'http_status' => $a->http_status, 'outcome' => $outcome,
                'events_received' => is_int($received) ? $received : null, 'message_count' => $message,
            ];
            $this->attempts[] = $key + [
                'attempt_number' => $a->attempt_number, 'attempt_outcome' => $outcome,
                'started_at' => $a->started_at->toISOString(), 'finished_at' => $a->finished_at?->toISOString(),
                'http_status' => $a->http_status, 'latency_ms' => $a->latency_ms,
                'queue_wait_seconds' => $i === 0 ? $wait : null, 'acknowledged' => $accepted,
                'message_count' => $message, 'events_received' => is_int($received) ? $received : null,
                'failure_category' => $accepted === false ? $outcome : null,
            ];
            $previous = $a;
        }
        $retries = max(0, count($records) - 1);
        if ($d) {
            if (! in_array($status, ['endpoint_accepted', 'failed'], true) || ! $records
                || (in_array($previous?->outcome, ['connection_error', 'http_error'], true)
                    && count($records) < ComparativeProtocol::spec()['fixed']['max_attempts'])) {
                $this->incomplete[] = 'unresolved_dispatch';
                $accepted = null;
            }
            if ($d->attempt_count !== count($records) || count($records) > ComparativeProtocol::spec()['fixed']['max_attempts']
                || ($status === 'endpoint_accepted') !== ($accepted === true)
                || ($previous?->http_status !== null && $d->last_http_status !== $previous->http_status)) {
                $this->errors[] = 'dispatch_history';
            }
            if ($previous?->http_status !== null && $meta) {
                foreach (['events_received', 'message_count'] as $field) {
                    if (($d->response_payload[$field] ?? null) !== ($previous->response_payload[$field] ?? null)) {
                        $this->errors[] = 'response_history';
                    }
                }
            }
            $payload = $d->request_payload;
            if (! $meta && ($key['consent_mode'] ?? null) === 'partial'
                && (($payload || $previous?->http_status !== null) && ! Ga4ServerPayloadFactory::analyticsOnly($payload ?? []))) {
                $this->errors[] = 'server_consent_payload';
            }
            if ($payload) {
                $sent = $meta ? ($payload['data'][0] ?? []) : ($payload['events'][0] ?? []);
                $uuid = $meta ? ($sent['event_id'] ?? null) : ($sent['params']['testbed_event_id'] ?? null);
                $name = $meta ? ($sent['event_name'] ?? null) : ($sent['name'] ?? null);
                if ($uuid !== $key['event_id'] || $name !== $key['provider_event_name']) $this->errors[] = 'server_identity';
                if (! $meta && (($sent['params']['testbed_run_id'] ?? null) !== $key['run_id']
                    || ($sent['params']['tracking_channel'] ?? null) !== 'server')) $this->errors[] = 'server_run_identity';
                if ($meta && array_intersect(['fbp', 'fbc'], array_keys($sent['user_data'] ?? []))) $this->errors[] = 'cookie_policy';
            }
            if ($meta && array_intersect(['fbp', 'fbc'], array_keys($d->request_context ?? []))) $this->errors[] = 'cookie_policy';
            $summary = [
                'event_id' => $key['event_id'], 'provider' => $d->provider, 'status' => $status,
                'acknowledged' => $status === 'endpoint_accepted', 'queued_at' => $d->queued_at->toISOString(),
                'queue_wait_seconds' => $wait, 'retry_count' => $retries, 'attempts' => $records,
            ];
            if ($snapshot !== null && $snapshot !== $summary) $this->errors[] = 'server_snapshot';
        }

        return [
            'server_status' => in_array($status, ['pending','processing','failed','endpoint_accepted'], true) ? $status : null,
            'server_http_status' => $previous?->http_status,
            'server_acknowledged' => $d && $d->provider === $key['provider'] && ComparativeProtocol::expectsServer($this->identity) ? $accepted : null,
            'attempt_count' => $d ? count($records) : null, 'retry_count' => $d ? $retries : null,
            'queue_wait_seconds' => $wait, 'last_attempt_ms' => $previous?->latency_ms,
            'total_attempt_ms' => $latencies ? array_sum($latencies) : null,
            'provider_message_count' => $messages ? array_sum($messages) : null,
        ];
    }
}
