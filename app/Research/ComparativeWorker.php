<?php

namespace App\Research;

use App\Jobs\DispatchServerTracking;
use App\Models\ExperimentRun;
use App\Models\Product;
use App\Models\ServerTrackingDispatch;
use App\Tracking\Ga4ServerPayloadFactory;
use App\Tracking\MetaServerPayloadFactory;
use App\Tracking\RetryableTrackingException;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ComparativeWorker
{
    public function collect(ExperimentRun $run, string $batch, int $position, bool $inspectOnly = false): array
    {
        $queue = ComparativeProtocol::queue($run);
        $issue = null;
        $stage = 'configuration_or_run';
        $started = null;
        try {
            $m = $run->metadata;
            $this->requireMatch(ComparativeProtocol::matches($run->getAttributes(), $m)
                && $run->status->value === 'completed' && $m['collection_batch_id'] === $batch
                && $m['schedule_position'] === $position
                && $m['configuration'] === ComparativeProtocol::configuration($m['experiment'] ?? null)['fingerprint']);

            $stage = 'ground_truth';
            $events = $run->groundTruthEvents()->orderBy('id')->get();
            $spec = ComparativeProtocol::spec($m['experiment'] ?? null);
            $this->requireMatch($events->map(fn ($e) => $e->event_name->value)->all() === array_keys($spec['events'])
                && $events->pluck('event_id')->unique()->count() === 4);
            $productId = Product::where('slug', $m['product_slug'])->sole()->id;
            foreach ($events as $event) {
                $items = $event->payload['items'] ?? null;
                $this->requireMatch(Str::isUuid($event->event_id) && $event->quantity === 1
                    && $event->value_minor === 12900 && $event->currency === 'EUR'
                    && ($event->product_id === $productId || ($event->product_id === null && count($items ?? []) === 1
                        && $items[0]['product_id'] === $productId && $items[0]['quantity'] === 1)));
            }

            $stage = 'dispatch_ownership_or_payload';
            $dispatches = $this->dispatches($run);
            $cell = $spec['conditions'][$m['condition_label']];
            $expected = ComparativeProtocol::expectsServer($cell) ? $events->pluck('id')->all() : [];
            if (! $expected && $dispatches->isNotEmpty()) {
                $stage = 'unexpected_dispatch';
            }
            $this->requireMatch($dispatches->pluck('ground_truth_event_id')->all() === $expected);
            $remaining = [];
            foreach ($dispatches as $i => $d) {
                $this->requireMatch($d->provider === $m['provider'] && $d->status->value === 'pending'
                    && $d->attempt_count === 0 && $d->attempts->isEmpty());
                if ($d->provider === 'meta') {
                    $payload = app(MetaServerPayloadFactory::class)->make($events[$i], $d->request_context);
                    $event = $payload['data'][0];
                    $this->requireMatch($d->target_id === config('tracking.meta.pixel_id')
                        && $d->api_version === config('tracking.meta.graph_api_version')
                        && $event['event_id'] === $events[$i]->event_id
                        && $event['event_name'] === $spec['events'][$events[$i]->event_name->value]
                        && parse_url($event['event_source_url'], PHP_URL_HOST) === parse_url($m['base_url'], PHP_URL_HOST)
                        && count($event['user_data']) === 2 && filled($payload['test_event_code']));
                } else {
                    $payload = app(Ga4ServerPayloadFactory::class)->make($events[$i]);
                    $this->requireMatch($d->target_id === config('tracking.ga4.server_measurement_id')
                        && $payload['events'][0]['params']['testbed_event_id'] === $events[$i]->event_id);
                }
                $remaining[$d->id] = 0;
            }

            $stage = 'queue_ownership';
            if (! $inspectOnly) {
                $started = $remaining ? now()->toISOString() : null;
                $deadline = hrtime(true) + $spec['fixed']['worker_horizon_seconds'] * 1e9;
                while (true) {
                    $stage = 'queue_ownership';
                    [$job, $id] = $this->reserve($queue, $remaining, $deadline);
                    if (! $remaining) {
                        break;
                    }
                    if (! $job) {
                        if (hrtime(true) >= $deadline) {
                            $issue = 'observation_horizon';
                            break;
                        }
                        usleep(250000);
                        continue;
                    }
                    $stage = 'worker_failure';
                    try {
                        app('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 3));
                    } catch (RetryableTrackingException) {
                        // Laravel has already released the job or marked its final attempt failed.
                    }
                    $attempt = ++$remaining[$id];
                    $d = ServerTrackingDispatch::findOrFail($id);
                    $this->requireMatch($d->attempt_count === $attempt && $d->provider === $m['provider']
                        && $d->experiment_run_id === $run->id);
                    if (! $job->isReleased()) {
                        unset($remaining[$id]);
                    }
                }
            }
        } catch (Throwable) {
            // Exceptions may include SQL bindings, request URLs or identifiers.
            $issue = $stage;
        }

        $rows = $this->dispatches($run)->map(function ($d) {
            return [
                'event_id' => $d->groundTruthEvent->event_id, 'provider' => $d->provider,
                'status' => $d->status->value, 'acknowledged' => $d->status->value === 'endpoint_accepted',
                'queued_at' => $d->queued_at->toISOString(),
                'queue_wait_seconds' => $d->first_attempted_at ? $d->first_attempted_at->timestamp - $d->queued_at->timestamp : null,
                'retry_count' => max(0, $d->attempt_count - 1),
                'attempts' => $d->attempts->sortBy('attempt_number')->values()->map(fn ($a) => [
                    'number' => $a->attempt_number, 'started_at' => $a->started_at->toISOString(),
                    'finished_at' => $a->finished_at?->toISOString(), 'latency_ms' => $a->latency_ms,
                    'http_status' => $a->http_status, 'outcome' => $a->outcome,
                    'events_received' => $a->response_payload['events_received'] ?? null,
                    'message_count' => $a->response_payload['message_count'] ?? null,
                ]),
            ];
        });
        $pending = DB::table('jobs')->where('queue', $queue)->count();
        if (! $inspectOnly && ($pending || $rows->contains(fn ($row) =>
            ! in_array($row['status'], ['endpoint_accepted', 'failed'], true)
            || $row['attempts']->isEmpty() || $row['attempts']->contains(fn ($a) =>
                in_array($a['outcome'], ['processing', 'invalid_payload'], true))))) {
            $issue ??= 'incomplete_or_invalid_dispatch';
        }

        return ['issue' => $issue, 'worker_started_at' => $started, 'remaining_jobs' => $pending, 'dispatches' => $rows];
    }

    private function dispatches(ExperimentRun $run)
    {
        return ServerTrackingDispatch::with(['groundTruthEvent', 'attempts'])
            ->where('experiment_run_id', $run->id)->orderBy('id')->get();
    }

    // Compare serialized bytes to locally constructed jobs. Never deserialize an unknown command.
    // Lock and reserve in the same database transaction, then release locks before network I/O.
    private function reserve(string $queue, array $remaining, float $deadline): array
    {
        return DB::transaction(function () use ($queue, $remaining, $deadline) {
            $jobs = DB::table('jobs')->where('queue', $queue)->lockForUpdate()->get();
            $this->requireMatch($jobs->count() === count($remaining));
            $commands = [];
            foreach ($remaining as $id => $attempts) {
                $commands[serialize((new DispatchServerTracking($id))->onQueue($queue)->afterCommit())] = $id;
            }
            $owned = [];
            foreach ($jobs as $row) {
                $p = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $command = $p['data']['command'] ?? '';
                $id = $commands[$command] ?? null;
                $this->requireMatch($id !== null && $row->reserved_at === null
                    && $row->attempts === $remaining[$id] && $row->attempts < 3
                    && ($row->attempts > 0 || $row->available_at <= now()->timestamp)
                    && $p['job'] === CallQueuedHandler::class.'@call'
                    && $p['data']['commandName'] === DispatchServerTracking::class
                    && $p['maxTries'] === 3 && $p['backoff'] === '5,30,120' && $p['retryUntil'] === null);
                unset($commands[$command]);
                $owned[$row->id] = [$id, $row->payload];
            }
            if (! $remaining || hrtime(true) >= $deadline) {
                return [null, null];
            }
            $job = Queue::connection('database')->pop($queue);
            if (! $job) {
                return [null, null];
            }
            [$id, $raw] = $owned[$job->getJobId()] ?? [null, null];
            $this->requireMatch($id !== null && $raw === $job->getRawBody());

            return [$job, $id];
        });
    }

    private function requireMatch(bool $valid): void
    {
        if (! $valid) {
            throw new RuntimeException('Comparative integrity check failed.');
        }
    }
}
