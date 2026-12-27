<?php
namespace App\Tracking;
use App\Models\GroundTruthEvent;
use Illuminate\Http\Request;

class TrackingCoordinator
{
    public function __construct(
        private ClientTrackingDelivery $client,
        private ServerTrackingScheduler $server,
        private Request $request,
    ) {
    }

    public function handle(GroundTruthEvent $event): void
    {
        $this->client->queueIfEligible($event);
        $context = array_filter([
            'client_user_agent' => $this->request->userAgent(),
            'fbp' => $this->request->cookie('_fbp'),
            'fbc' => $this->request->cookie('_fbc'),
            // Use the canonical request URL without query parameters.
            'event_source_url' => $this->request->url(),
        ]);
        if ($event->experimentRun && TrackingProviders::cookieFreeMeta($event->experimentRun)) {
            // Pixel may set its normal cookies. Keep them out of this pilot's
            // persisted request context, even on later funnel requests.
            if (TrackingProviders::comparative($event->experimentRun) || $event->experimentRun->metadata['meta_pilot'] === 'unblocked') {
                unset($context['fbp'], $context['fbc']);
            }
            // Local WAMP pilots only. Never forward proxy headers, a public
            // address or a substitute if the request did not arrive locally.
            $peer = $this->request->server('REMOTE_ADDR');
            if (in_array($peer, ['127.0.0.1', '::1'], true)) {
                $context['client_ip_address'] = $peer;
            }
        }
        $this->server->schedule($event, $context);
    }
}
