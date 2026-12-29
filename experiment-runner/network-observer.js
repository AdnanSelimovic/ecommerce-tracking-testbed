import { classifyRequest, findKnownUuids, requestFingerprint } from './provider-classifier.js';
import { createHash } from 'node:crypto';

export class NetworkObserver {
    constructor(context, knownUuids, policy = null, extensionActive = false) {
        this.knownUuids = knownUuids;
        this.policy = policy;
        this.extensionActive = extensionActive;
        this.requests = new Map();
        this.records = [];
        context.on('request', (request) => this.request(request));
        context.on('response', (response) => this.response(response));
        context.on('requestfinished', (request) => this.finished(request));
        context.on('requestfailed', (request) => this.failed(request));
    }

    request(request) {
        const classified = classifyRequest(request.url());
        if (!classified) return;
        const url = new URL(request.url());
        this.requests.set(request, { classified, request, observedAt: new Date(), responseStatus: null, url });
    }

    response(response) {
        const item = this.requests.get(response.request());
        if (item) item.responseStatus = response.status();
    }

    finished(request) { this.record(request, 'finished'); }

    failed(request) {
        const item = this.requests.get(request);
        const intentionallyBlocked = this.policy?.wasIntentionallyBlocked(request) ?? false;
        const outcome = intentionallyBlocked ? 'blocked_by_client'
            : item?.responseStatus === null ? 'failed' : 'response_received_aborted';

        this.record(request, outcome, request.failure()?.errorText ?? 'Browser transport failure', intentionallyBlocked);
    }

    record(request, outcome, failureText = null, intentionallyBlocked = false) {
        const item = this.requests.get(request);
        if (!item) return;
        this.requests.delete(request);
        const finishedAt = new Date();
        const postData = request.postData();
        const base = {
            provider: item.classified.provider, layer: 'network', resource_kind: item.classified.resourceKind,
            outcome, request_method: request.method(), request_host: item.url.hostname,
            request_path: item.url.pathname, request_fingerprint: requestFingerprint(request.method(), request.url(), postData),
            observed_at: item.observedAt.toISOString(), finished_at: finishedAt.toISOString(),
            duration_ms: finishedAt - item.observedAt, response_status: item.responseStatus,
            failure_text: failureText,
            metadata: intentionallyBlocked ? { blocking_mode: 'controlled', policy_decision: 'block' } : null,
        };
        // DNR may reject before Playwright sees a route. This error alone
        // is evidence of client blocking, not proof of the responsible rule.
        if (this.extensionActive && outcome === 'failed' && failureText === 'net::ERR_BLOCKED_BY_CLIENT') {
            base.metadata = { blocking_mode: 'actual', before_route: !this.policy.routedRequests.has(request) };
        }
        this.records.push({ base, rawUrl: request.url(), rawPostData: postData });
    }

    // A read-only snapshot at the comparative cutoff. Preserve outstanding
    // requests separately from clean finishes, aborts and actual failures.
    comparativeObservations(destinationDigest) {
        const pending = [...this.requests.values()].map(({ request, classified, observedAt, responseStatus, url }) => ({
            rawUrl: request.url(), rawPostData: request.postData(),
            base: {
                provider: classified.provider, layer: 'network', resource_kind: classified.resourceKind,
                outcome: 'pending_at_cutoff', response_status: responseStatus, observed_at: observedAt.toISOString(),
                request_host: url.hostname, request_path: url.pathname, request_method: request.method(),
                request_fingerprint: requestFingerprint(request.method(), request.url(), request.postData()),
            },
        }));
        return [...this.records, ...pending].map(({ base, rawUrl, rawPostData }) => {
            if (base.resource_kind !== 'event_transport') return base;
            const params = new URL(rawUrl).searchParams;
            for (const line of (rawPostData ?? '').split(/\r?\n/)) {
                for (const [key, value] of new URLSearchParams(line)) params.append(key, value);
            }
            const one = (key) => params.getAll(key).length === 1 ? params.get(key) : null;
            const meta = base.provider === 'meta';
            const uuid = one(meta ? 'eid' : 'ep.testbed_event_id');
            const destination = one(meta ? 'id' : 'tid');
            const matches = !!destination && createHash('sha256').update(destination).digest('hex') === destinationDigest;
            return {
                ...base, provider_event_name: one(meta ? 'ev' : 'en'),
                metadata: { ...base.metadata, destination_matches: matches },
                ...(this.knownUuids.includes(uuid) ? { ground_truth_event_id: uuid, correlation_method: 'embedded_event_uuid' } : {}),
            };
        });
    }

    observations(ga4Destination = null) {
        return this.records.map(({ base, rawUrl, rawPostData }) => {
            // Only the new GA4 control requires a single explicit event
            // parameter. Keep historical collector correlation unchanged.
            if (ga4Destination !== null && base.provider === 'ga4' && base.resource_kind === 'event_transport') {
                const params = new URL(rawUrl).searchParams;
                for (const line of (rawPostData ?? '').split(/\r?\n/)) {
                    for (const [key, value] of new URLSearchParams(line)) params.append(key, value);
                }
                const ids = params.getAll('ep.testbed_event_id');
                const match = ids.length === 1 && this.knownUuids.includes(ids[0]);
                return {
                    ...base, provider_event_name: params.getAll('en').length === 1 ? params.get('en') : null,
                    metadata: { destination_matches: !!ga4Destination && params.getAll('tid').length === 1 && params.get('tid') === ga4Destination },
                    ...(match ? { ground_truth_event_id: ids[0], correlation_method: 'embedded_event_uuid' } : {}),
                };
            }
            if (base.provider === 'meta' && base.resource_kind === 'event_transport') {
                const params = new URL(rawUrl).searchParams;
                for (const [key, value] of new URLSearchParams(rawPostData ?? '')) params.append(key, value);
                const ids = [...new Set(params.getAll('eid'))];
                const match = ids.length === 1 && this.knownUuids.includes(ids[0]);
                return {
                    ...base, provider_event_name: params.get('ev'),
                    metadata: { ...base.metadata, pixel_id: params.get('id'), timestamp_ms: params.get('ts'),
                        value: params.get('cd[value]'), currency: params.get('cd[currency]'),
                        contents: params.get('cd[contents]'), num_items: params.get('cd[num_items]') },
                    ...(match ? { ground_truth_event_id: ids[0], correlation_method: 'embedded_event_uuid' } : {}),
                };
            }
            const matches = base.resource_kind === 'event_transport'
                ? findKnownUuids(rawUrl, rawPostData, this.knownUuids) : [];
            if (matches.length === 1) return { ...base, ground_truth_event_id: matches[0], correlation_method: 'embedded_event_uuid' };
            return { ...base, metadata: matches.length > 1 ? { ...(base.metadata ?? {}), matching_event_uuids: matches } : base.metadata };
        });
    }
}
