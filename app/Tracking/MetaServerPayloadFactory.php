<?php

namespace App\Tracking;

use App\Models\GroundTruthEvent;
use InvalidArgumentException;

class MetaServerPayloadFactory
{
    public function __construct(private ClientTrackingPayloadFactory $base, private MetaClientEventMapper $mapper) {}

    public function make(GroundTruthEvent $event, array $context): array
    {
        $mapped = $this->mapper->map($this->base->make($event));
        $source = $context['event_source_url'] ?? '';
        $agent = $context['client_user_agent'] ?? '';
        $user = ['client_user_agent' => $agent];
        if ($event->experimentRun && TrackingProviders::cookieFreeMeta($event->experimentRun)) {
            $peer = $context['client_ip_address'] ?? null;
            if (! in_array($peer, ['::1', '127.0.0.1'], true) || isset($context['fbp']) || isset($context['fbc'])) {
                throw new InvalidArgumentException('Pilot requires a direct loopback peer and no Meta cookies.');
            }
            $user['client_ip_address'] = $peer;
        }
        foreach (['fbp', 'fbc'] as $key) {
            $cookie = $context[$key] ?? null;
            $pattern = $key === 'fbp' ? '/^fb\.\d+\.\d{13}\.\d+$/D' : '/^fb\.\d+\.\d{13}\.[a-zA-Z0-9_-]+$/D';
            if (is_string($cookie) && preg_match($pattern, $cookie)) {
                $user[$key] = $cookie;
            }
        }

        if (! filter_var($source, FILTER_VALIDATE_URL) || ! in_array(parse_url($source, PHP_URL_SCHEME), ['http', 'https'], true)
            || blank($agent) || count($user) < 2) {
            throw new InvalidArgumentException('Missing website URL, user agent or matching parameter.');
        }
        if ($event->occurred_at->isFuture() || $event->occurred_at->lt(now()->subDays(7))) {
            throw new InvalidArgumentException('Event time outside the Meta submission window.');
        }

        $payload = ['data' => [[
            'event_name' => $mapped['name'],
            'event_time' => $event->occurred_at->timestamp,
            'event_id' => $event->event_id,
            'action_source' => 'website',
            'event_source_url' => $source,
            'user_data' => $user,
            'custom_data' => $mapped['params'],
        ]]];

        $code = config('tracking.meta.capi_test_event_code');
        if (filled($code)) {
            $payload['test_event_code'] = $code;
        } elseif (TrackingProviders::metaValidation($event->experimentRun) || TrackingProviders::comparative($event->experimentRun)) {
            throw new InvalidArgumentException('Meta validation requires a test event code.');
        }

        return $payload;
    }
}
