import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { classifyRequest } from './provider-classifier.js';

export const protocol = JSON.parse(readFileSync(new URL('./comparative-protocol.json', import.meta.url)));
const experiments = JSON.parse(readFileSync(new URL('./comparative-experiments.json', import.meta.url)));

export function protocolFor(experiment) {
    if (experiment === undefined) return protocol;
    if (!Object.hasOwn(experiments, experiment)) throw new Error('Choose --experiment=e1 or --experiment=e2');
    const design = experiments[experiment];
    const fixed = { ...protocol.fixed, experiment, protocol_version: 2, ...design.browser_settings };
    const conditions = { ...(experiment === 'e1' ? protocol.conditions : {}), ...design.conditions };
    if (experiment === 'e2') {
        for (const key of ['privacy_mode', 'consent_mode', 'javascript_enabled']) delete fixed[key];
    }
    for (const [label, cell] of Object.entries(conditions)) {
        const consent = cell.consent_mode ?? fixed.consent_mode;
        const allowed = consent === 'full' || (consent === 'partial' && cell.provider === 'ga4');
        conditions[label] = {
            ...cell,
            browser_expectation: !allowed ? 'consent_denied' : cell.javascript_enabled === false ? 'javascript_disabled' : 'enabled',
            server_expectation: cell.tracking_mode === 'client_only' ? 'client_only' : allowed ? 'enabled' : 'consent_denied',
        };
    }
    return { ...protocol, ...design, fixed, conditions, version: 2 };
}

export const digest = (value) => createHash('sha256').update(value).digest('hex');
export const isUuid = (value) => typeof value === 'string' && /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(value);

// Count every external request, including SDK calls with no terminal callback.
// Never retain the query, body, Pixel path identifier or arbitrary URL paths.
export function trafficKind(raw, provider, destination) {
    const url = new URL(raw);
    if (url.origin === protocol.fixed.base_url) return 'local';
    const known = classifyRequest(raw);
    if (known) return known.provider === provider ? 'tracker' : 'foreign';
    if (url.hostname === 'connect.facebook.net') {
        if (provider !== 'meta') return 'foreign';
        if (/^\/+log\/error\/?$/.test(url.pathname)) return 'meta_sdk_diagnostic';
        if (url.pathname.startsWith('/signals/config/')) {
            return digest(url.pathname.split('/')[3]) === destination ? 'meta_config' : 'wrong_config';
        }
    }
    return 'unexpected';
}

export function assessBrowser(slot, events, observations, audit) {
    const issues = [];
    const review = [];
    const expected = Object.keys(protocol.events);
    if (events.length !== 4 || new Set(events.map((e) => e.event_id)).size !== 4
        || events.some((e, i) => e.event_name !== expected[i] || !isUuid(e.event_id))) issues.push('ground_truth');
    const network = observations.filter((row) => row.layer === 'network');
    const transports = network.filter((row) => row.resource_kind === 'event_transport');
    const calls = observations.filter((row) => row.layer === 'js_invocation' && row.resource_kind === 'event_transport');
    const traffic = audit.traffic;
    const enabled = (slot.browser_expectation ?? 'enabled') === 'enabled';
    if (!enabled && (observations.length || Object.values(traffic).some(Boolean))) {
        issues.push(slot.browser_expectation === 'consent_denied' ? 'browser_consent_violation' : 'javascript_disabled_activity');
    }
    if (observations.some((row) => row.provider !== slot.provider) || traffic.foreign) issues.push('foreign_provider');
    if (traffic.wrong_config || audit.bad_config) issues.push('storefront_configuration');
    const actual = slot.blocking_mode === 'actual';
    const extensionErrors = network.filter(r => r.metadata?.blocking_mode === 'actual');
    const beforeRoute = extensionErrors.filter(r => r.metadata.before_route === true).length;
    if (actual || audit.profile_checks !== undefined) {
        const expectedActivation = actual ? experiments.e1.browser_settings.ubol_runtime_sha256 : 'absent';
        if (audit.profile_checks !== 5 || audit.ubol_activation !== expectedActivation) issues.push('browser_profile');
    }
    if (actual && network.some(r => r.outcome === 'failed' && r.failure_text === 'net::ERR_BLOCKED_BY_CLIENT'
        && r.response_status == null && r.metadata?.blocking_mode !== 'actual')) issues.push('extension_evidence');
    if (extensionErrors.some(r => !actual || r.outcome !== 'failed' || r.response_status != null
        || r.failure_text !== 'net::ERR_BLOCKED_BY_CLIENT' || typeof r.metadata.before_route !== 'boolean'
        || r.metadata.policy_decision !== undefined)) issues.push('extension_evidence');
    if (audit.page_checks !== 4 || audit.routed_documents < 4 || network.length !== (traffic.tracker ?? 0)
        || audit.routed_tracker + beforeRoute !== network.length) issues.push('instrumentation');
    const controlled = slot.blocking_mode === 'controlled';
    if (audit.policy_errors || network.some((row) => controlled
        ? row.outcome !== 'blocked_by_client' || row.metadata?.policy_decision !== 'block' || row.response_status != null
        : row.outcome === 'blocked_by_client')) issues.push('blocking_policy');
    if (traffic.unexpected) review.push('unexpected_external_traffic');
    if (controlled && !network.length) review.push('no_blocking_opportunity');
    if (audit.page_errors) review.push('page_errors');

    const ids = new Set(events.map((event) => event.event_id));
    const unmatched = transports.filter((row) => !ids.has(row.ground_truth_event_id)).length;
    if (unmatched) review.push('unmatched_transport');
    if (enabled && (calls.length !== 4 || calls.some((r) => !ids.has(r.ground_truth_event_id)))) review.push('invocation_count');
    const rows = events.map(({ event_id, event_name }) => {
        const name = slot.provider === 'meta' ? protocol.events[event_name] : event_name;
        const correlated = transports.filter((r) => r.ground_truth_event_id === event_id);
        const correct = (r) => r.provider === slot.provider && r.provider_event_name === name;
        const invocations = calls.filter((r) => r.ground_truth_event_id === event_id && correct(r)).length;
        const identified = correlated.filter((r) => correct(r) && r.correlation_method === 'embedded_event_uuid'
            && r.metadata?.destination_matches === true);
        const qualifying = identified.filter((r) => ['finished', 'response_received_aborted'].includes(r.outcome)
            && r.response_status >= 200 && r.response_status < 300);
        if (identified.length !== correlated.length) review.push('transport_identity');
        if (enabled && invocations !== 1) review.push('invocation_count');
        if (correlated.length > 1) review.push('duplicate_transport');
        return {
            event_id, event_name, invocations, correlated: correlated.length, qualifying: qualifying.length,
            response: qualifying.length > 0, strict: qualifying.some((r) => r.outcome === 'finished'),
        };
    });
    return { issues, review: [...new Set(review)], audit, unmatched, events: rows };
}
