// Generate only local, deterministic test records. No browser or queue imports.
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { plan } from '../../experiment-runner/collect-comparative.js';
import { assessBrowser, digest, protocol } from '../../experiment-runner/comparative-evidence.js';

const [dir, mode, count, variant, experiment] = process.argv.slice(2);
const batch = plan({ mode, id: 'fixture', experiment: experiment || undefined }, {
    git_commit: 'a'.repeat(40), git_dirty: false, node_version: process.version, playwright_version: protocol.fixed.playwright_version,
});
batch.configuration = 'c'.repeat(64);
batch.created_at = '2026-01-01T00:00:00.000Z';
const uuid = (n) => '58051ed2-4f4e-48de-8876-' + String(n).padStart(12, '0');
const stamp = (n) => new Date(Date.UTC(2026, 0, 1, 0, 0, n)).toISOString().replace('.000Z', '.000000Z');
const write = (path, value) => {
    const bytes = JSON.stringify(value, null, 2) + '\n';
    writeFileSync(path, bytes);
    return digest(bytes);
};
mkdirSync(dir, { recursive: true });
for (const slot of batch.runs.slice(0, Number(count))) {
    const { provider, condition_label: label, schedule_position: position } = slot;
    const meta = provider === 'meta';
    const blocked = slot.blocking_mode === 'controlled';
    const events = Object.keys(protocol.events).map((event_name, i) => ({ event_name, event_id: uuid(1000 + position * 10 + i) }));
    const obs = [];
    const server = [];
    for (const [i, event] of events.entries()) {
        const key = { provider, ground_truth_event_id: event.event_id, resource_kind: 'event_transport',
            provider_event_name: meta ? protocol.events[event.event_name] : event.event_name };
        obs.push({ ...key, layer: 'js_invocation', outcome: 'issued' });
        if (label === 'I' && i === 0) {
            obs.push({ provider, layer: 'network', resource_kind: 'script', outcome: 'failed',
                failure_text: 'net::ERR_BLOCKED_BY_CLIENT', metadata: { blocking_mode: 'actual', before_route: true } });
        } else if (label === 'I' && i === 1) {
            obs.push({ ...key, layer: 'network', outcome: 'failed', failure_text: 'net::ERR_CONNECTION_RESET' });
        } else if (label === 'J' && i === 0) {
            obs.push({ ...key, layer: 'network', outcome: 'failed', failure_text: 'net::ERR_BLOCKED_BY_CLIENT',
                metadata: { blocking_mode: 'actual', before_route: false } });
        } else if (label === 'A' && experiment === 'e1' && i === 0) {
            obs.push({ ...key, layer: 'network', outcome: 'failed', failure_text: 'net::ERR_BLOCKED_BY_CLIENT' });
        } else if (blocked) {
            obs.push({ provider, layer: 'network', resource_kind: 'script', outcome: 'blocked_by_client',
                metadata: { policy_decision: 'block' } });
        } else if (variant !== 'no_transports' && !(i === 3 && (label === 'B' || (label === 'A' && slot.round === 2)))) {
            const request = { ...key, layer: 'network', outcome: !meta && i === 0 ? 'response_received_aborted' : 'finished',
                correlation_method: 'embedded_event_uuid', response_status: meta ? 200 : 204, metadata: { destination_matches: true } };
            if (variant === 'wrong_destination' && i === 2) request.metadata.destination_matches = false;
            obs.push(request);
            if (label === 'B' && i === 1) obs.push({ ...request });
            if (label === 'F' && !i) obs.push({ ...request, ground_truth_event_id: null, correlation_method: null });
        }
        if (slot.browser_expectation && slot.browser_expectation !== 'enabled') obs.length = 0;
        if (slot.tracking_mode === 'client_only' || slot.server_expectation === 'consent_denied') continue;
        const rejected = (label === 'B' && i === 2) || (variant === 'meta_rejected' && label === 'F' && i === 0);
        const retry = label === 'B' && i === 1;
        const pending = variant === 'pending' && position === 2 && i === 1;
        const attempt = (number, status, outcome, latency) => ({
            number, started_at: stamp(41 + i + 6 * (number - 1)), finished_at: stamp(42 + i + 6 * (number - 1)),
            latency_ms: latency, http_status: status, outcome, events_received: meta ? (rejected ? 0 : 1) : null, message_count: meta ? 1 : null,
        });
        const attempts = pending ? [] : [
            ...(retry ? [attempt(1, 503, 'http_error', 50)] : []),
            attempt(retry ? 2 : 1, meta ? 200 : rejected ? 400 : 204, rejected ? 'provider_rejected' : 'endpoint_accepted', 10 * (i + 1)),
        ];
        server.push({ event_id: event.event_id, provider, status: pending ? 'pending' : rejected ? 'failed' : 'endpoint_accepted',
            acknowledged: !pending && !rejected, queued_at: stamp(i * 10), queue_wait_seconds: pending ? null : 41 - 9 * i,
            retry_count: Math.max(0, attempts.length - 1), attempts });
    }
    for (const o of obs) {
        o.observed_at = '2026-01-01T00:00:00.123Z';
        if (o.layer === 'network') {
            o.finished_at = '2026-01-01T00:00:00.143Z';
            o.duration_ms = 20;
            o.request_fingerprint = digest(JSON.stringify(o));
            if (o.outcome !== 'finished') o.failure_text ??= 'SENSITIVE-URL';
        }
    }
    const tracker = obs.filter((o) => o.layer === 'network').length;
    const audit = { page_checks: 4, page_errors: 0, bad_config: 0, routed_documents: 4, routed_tracker: tracker,
        policy_errors: 0, traffic: { tracker, ...(label === 'F' ? { meta_sdk_diagnostic: 1 } : {}) } };
    if (experiment === 'e1') {
        audit.ubol_activation = slot.blocking_mode === 'actual' ? batch.fixed_conditions.ubol_runtime_sha256 : 'absent';
        audit.profile_checks = 5;
        audit.routed_tracker -= obs.filter(o => o.metadata?.before_route).length;
    }
    slot.browser = assessBrowser(slot, events, obs, audit);
    if (variant === 'drift' && label === 'I') audit.ubol_activation = 'absent';
    slot.server = { issue: null, worker_started_at: server.length ? stamp(41) : null, remaining_jobs: 0, dispatches: server };
    slot.run_id = uuid(position);
    slot.status = 'completed';
    slot.artifact_directory = join('fixture', slot.run_id);
    const folder = join(dir, slot.run_id);
    mkdirSync(folder);
    slot.artifact_hashes = [write(join(folder, 'browser-summary.json'), slot.browser), write(join(folder, 'browser-observations.json'), obs)];
}
if (variant === 'failed') batch.runs[Number(count)].status = 'failed';
write(join(dir, 'manifest.json'), { ...batch, checksum: digest(JSON.stringify(batch)) });
