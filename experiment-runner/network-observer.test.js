import { EventEmitter } from 'node:events';
import test from 'node:test';
import assert from 'node:assert/strict';
import { NetworkObserver } from './network-observer.js';
import { ga4ControlCounts, unblockedProblems } from './unblocked-validation.js';

const eventId = '11111111-1111-4111-8111-111111111111';

test('GA4 validation matches only the explicit event parameter, including form bodies', () => {
    const context = new EventEmitter();
    const observer = new NetworkObserver(context, [eventId]);
    for (const query of ['ep.testbed_event_id=' + eventId, 'dl=' + eventId, 'ep.testbed_event_id=' + eventId + '&ep.testbed_event_id=other']) {
        const request = new FakeRequest('https://www.google-analytics.com/g/collect?tid=G-TEST');
        request.postData = () => 'en=purchase&' + query;
        context.emit('request', request);
        context.emit('requestfinished', request);
    }
    const rows = observer.observations('G-TEST');
    assert.deepEqual(rows.map((row) => row.ground_truth_event_id), [eventId, undefined, undefined]);
    assert.equal(rows[0].provider_event_name, 'purchase');
    assert.equal(rows[0].metadata.destination_matches, true);
    assert.equal(observer.observations('G-OTHER')[0].metadata.destination_matches, false);
});

test('GA4 controls separate script callbacks, network loads and aborted event responses', () => {
    const script = { provider: 'ga4', resource_kind: 'script', outcome: 'finished' };
    const transport = { provider: 'ga4', resource_kind: 'event_transport', layer: 'network' };
    assert.deepEqual(ga4ControlCounts([
        { ...script, layer: 'js_invocation' }, { ...script, layer: 'network' },
        { ...transport, outcome: 'response_received_aborted' }, { ...transport, outcome: 'failed' },
    ]), { ga4_loader_finished_count: 1, ga4_event_response_aborted_count: 1 });
});

test('GA4 controls retain aborted responses and flag missing, duplicate or foreign evidence', () => {
    const events = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'].map((event_name, i) => ({ event_name, event_id: String(i) }));
    const rows = events.flatMap(({ event_name, event_id }) => ['js_invocation', 'network', 'network'].map((layer, i) => ({
        layer, provider: 'ga4', ground_truth_event_id: event_id, provider_event_name: event_name,
        resource_kind: i === 2 ? 'script' : 'event_transport', metadata: { destination_matches: true },
        outcome: 'finished', response_status: 204,
    })));
    const summary = { external_requests: { 'GET www.googletagmanager.com /gtag/js': 4, 'POST www.google-analytics.com /g/collect': 4 } };
    const validate = (observed) => unblockedProblems('ga4', events, observed, summary, 'G-TEST');
    assert.deepEqual(validate(rows), []);
    assert.ok(validate(rows.slice(1)).length);
    assert.ok(validate([...rows, rows[1]]).length);
    assert.ok(validate([...rows, { provider: 'meta' }]).length);
    rows[1].outcome = 'response_received_aborted';
    assert.match(validate(rows)[0], /response_received_aborted, HTTP 204/);
    assert.equal(rows[1].response_status, 204);
});

test('Meta matches only exact eid fields from URL or form data and retains distinct requests', () => {
    const context = new EventEmitter();
    const ids = [];
    const observer = new NetworkObserver(context, ids);
    for (const [query, body] of [
        ['eid=' + eventId, null], ['', 'eid=' + eventId + '&cd%5Bcurrency%5D=EUR'],
        ['dl=' + eventId, null], ['eid=' + eventId, 'eid=conflict'],
    ]) {
        const request = new FakeRequest('https://www.facebook.com/tr/?ev=Purchase&id=123&' + query);
        request.postData = () => body;
        context.emit('request', request);
        context.emit('requestfinished', request);
    }
    ids.push(eventId);
    const rows = observer.observations();
    assert.deepEqual(rows.map((row) => row.ground_truth_event_id), [eventId, eventId, undefined, undefined]);
    assert.equal(rows[0].provider_event_name, 'Purchase');
    assert.equal(rows[0].metadata.pixel_id, '123');
    assert.equal(rows[1].metadata.currency, 'EUR');
});

class FakeRequest {
    constructor(url = `https://www.google-analytics.com/g/collect?testbed_event_id=${eventId}`) {
        this.urlValue = url;
    }

    url() { return this.urlValue; }
    method() { return 'POST'; }
    postData() { return null; }
    failure() { return { errorText: 'net::ERR_ABORTED' }; }
}

function observeLifecycle(callback) {
    const context = new EventEmitter();
    const observer = new NetworkObserver(context, [eventId]);
    const request = new FakeRequest();
    context.emit('request', request);
    callback(context, request);
    return observer.observations()[0];
}

test('preserves a received 204 followed by requestfailed as response_received_aborted', () => {
    const observation = observeLifecycle((context, request) => {
        context.emit('response', { request: () => request, status: () => 204 });
        context.emit('requestfailed', request);
    });

    assert.equal(observation.outcome, 'response_received_aborted');
    assert.equal(observation.response_status, 204);
    assert.equal(observation.failure_text, 'net::ERR_ABORTED');
    assert.equal(observation.ground_truth_event_id, eventId);
});

test('records requestfailed without a response as a true failure', () => {
    const observation = observeLifecycle((context, request) => context.emit('requestfailed', request));

    assert.equal(observation.outcome, 'failed');
    assert.equal(observation.response_status, null);
});

test('records a normal completed request as finished', () => {
    const observation = observeLifecycle((context, request) => {
        context.emit('response', { request: () => request, status: () => 204 });
        context.emit('requestfinished', request);
    });

    assert.equal(observation.outcome, 'finished');
    assert.equal(observation.response_status, 204);
    assert.equal(observation.failure_text, null);
});

test('marks a policy-known request as blocked_by_client instead of a network failure', () => {
    const context = new EventEmitter();
    let blockedRequest;
    const policy = { wasIntentionallyBlocked: (request) => request === blockedRequest };
    const observer = new NetworkObserver(context, [eventId], policy);
    const request = new FakeRequest('https://www.googletagmanager.com/gtag/js?id=G-X');
    blockedRequest = request;
    context.emit('request', request);
    context.emit('requestfailed', request);

    const observation = observer.observations()[0];
    assert.equal(observation.outcome, 'blocked_by_client');
    assert.deepEqual(observation.metadata, { blocking_mode: 'controlled', policy_decision: 'block' });
});
