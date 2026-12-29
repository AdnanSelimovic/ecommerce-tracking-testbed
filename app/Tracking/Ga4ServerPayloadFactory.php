<?php

namespace App\Tracking;

use App\Models\ExperimentRun;
use App\Models\GroundTruthEvent;
use InvalidArgumentException;

class Ga4ServerPayloadFactory
{
    public const DENIED_ADS = ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'];

    public function __construct(private ClientTrackingPayloadFactory $base, private Ga4ClientEventMapper $mapper) {}

    public function clientId(ExperimentRun $run): string
    {
        $hash = hash('sha256', $run->run_id);

        return ((int) (hexdec(substr($hash, 0, 7)) % 900000000) + 100000000).'.'
            .((int) (hexdec(substr($hash, 7, 7)) % 900000000) + 100000000);
    }

    public function make(GroundTruthEvent $e): array
    {
        $run = $e->experimentRun;
        if (! $run || ! TrackingProviders::allows($run, 'ga4')) {
            throw new InvalidArgumentException('GA4 delivery is not permitted.');
        }
        $event = $this->mapper->map($this->base->make($e));
        $event['params']['tracking_channel'] = 'server';
        $event['params']['session_id'] = $run->started_at->timestamp;
        $payload = [
            'client_id' => $this->clientId($run),
            'timestamp_micros' => $e->occurred_at->getTimestamp() * 1000000,
            'events' => [$event],
        ];
        if ($run->consent_mode === 'partial') {
            // Storage is gated locally. Only the two advertising signals belong in MP consent.
            $payload['consent'] = self::DENIED_ADS;
            if (! self::analyticsOnly($payload)) {
                throw new InvalidArgumentException('Unexpected analytics fields.');
            }
        }

        return $payload;
    }

    public static function analyticsOnly(array $payload): bool
    {
        $event = $payload['events'][0] ?? [];
        $params = $event['params'] ?? [];

        return count($payload) === 4 && isset($payload['client_id'], $payload['timestamp_micros'])
            && count($payload['consent'] ?? []) === 2 && ! array_diff_assoc(self::DENIED_ADS, $payload['consent'])
            && count($payload['events'] ?? []) === 1 && isset($event['name'], $event['params']) && count($event) === 2
            && ! array_diff(array_keys($params), ['currency', 'value', 'items', 'testbed_event_id', 'testbed_run_id',
                'tracking_channel', 'transaction_id', 'session_id'])
            && ! array_filter($params['items'] ?? [], fn ($item) => array_diff(array_keys($item),
                ['item_id', 'item_name', 'price', 'quantity']));
    }
}
