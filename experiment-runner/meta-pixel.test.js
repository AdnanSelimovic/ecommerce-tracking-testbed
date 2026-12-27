import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { metaBrowserProblems } from './meta-validation.js';
import { unblockedProblems } from './unblocked-validation.js';

test('browser validation detects missing, duplicate, misnamed and gateway traffic', () => {
    const names = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'Purchase'];
    const events = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase']
        .map((event_name, i) => ({ event_name, event_id: String(i) }));
    const rows = names.flatMap((provider_event_name, i) => ['js_invocation', 'network'].map((layer) => ({
        layer, provider_event_name, provider: 'meta', resource_kind: 'event_transport', ground_truth_event_id: String(i),
        outcome: 'finished', response_status: 200, metadata: { pixel_id: '123' },
    })));
    const requests = { 'GET www.facebook.com /tr/': 4 };
    const blocked = rows.map((row) => row.layer === 'js_invocation' ? row : {
        provider: 'meta', layer: 'network', resource_kind: 'script', outcome: 'blocked_by_client',
        response_status: null, metadata: { policy_decision: 'block' },
    });
    const loaders = { 'GET connect.facebook.net /en_US/fbevents.js': 4 };
    assert.deepEqual(metaBrowserProblems(events, blocked, loaders, 'controlled'), []);
    assert.ok(metaBrowserProblems(events, blocked.slice(1), loaders, 'controlled').length);
    assert.ok(metaBrowserProblems(events, blocked, requests, 'controlled').length);
    assert.deepEqual(metaBrowserProblems(events, [], {}, 'javascript_disabled'), []);
    assert.ok(metaBrowserProblems(events, blocked, loaders, 'javascript_disabled').length);
    assert.deepEqual(metaBrowserProblems(events, rows, requests), []);
    assert.deepEqual(metaBrowserProblems(events, rows, requests, 'unblocked'), []);
    assert.ok(metaBrowserProblems(events, blocked, loaders, 'unblocked').length);
    const summary = {
        meta_config_responses: Array(4).fill({ status: 200, matches: true }), meta_cookies_present: { fbp: true },
        external_requests: { ...requests, ...loaders, 'GET connect.facebook.net /signals/config/:pixel': 4 },
    };
    const withLoaders = [...rows, ...Array(4).fill({ provider: 'meta', layer: 'network', resource_kind: 'script', outcome: 'finished', response_status: 200 })];
    assert.deepEqual(unblockedProblems('meta', events, withLoaders, summary, '123'), []);
    const extra = { ...summary, external_requests: { ...summary.external_requests, 'GET connect.facebook.net /other': 1 } };
    assert.ok(unblockedProblems('meta', events, withLoaders, extra, '123').length);
    assert.ok(unblockedProblems('meta', events, withLoaders, summary, '456').length);
    assert.ok(unblockedProblems('meta', events, rows, summary, '123').length);
    assert.ok(metaBrowserProblems(events, rows.slice(1), requests).length);
    assert.ok(metaBrowserProblems(events, [...rows, rows[1]], requests).length);
    assert.ok(metaBrowserProblems(events, rows, { ...requests, 'POST gateway.test /events': 1 }).length);
    rows[1].provider_event_name = 'PageView';
    assert.ok(metaBrowserProblems(events, rows, requests).length);
});

test('Pixel disables automatic configuration before a single init and sends only the supplied events', () => {
    const scripts = [];
    const document = {
        createElement: () => ({ addEventListener() {} }),
        head: { appendChild: (script) => scripts.push(script.src) },
    };
    const events = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'Purchase'].map((name, i) => ({
        meta: { name, params: { currency: 'EUR', value: 10 }, options: { eventID: String(i) } },
    }));
    const config = { ga4: { enabled: false }, meta: { enabled: true, pixel_id: '123' } };
    const window = { testbedClientTracking: { events, config }, dispatchEvent() {} };
    runInNewContext(readFileSync(new URL('../resources/js/client-tracking.js', import.meta.url), 'utf8'),
        { window, document, CustomEvent: class {} });
    assert.equal(window._fbq, window.fbq);
    assert.deepEqual(scripts, ['https://connect.facebook.net/en_US/fbevents.js']);
    assert.deepEqual(Array.from(window.fbq.queue, (args) => [...args]), [
        ['set', 'autoConfig', false, '123'], ['skipOpenbridge', '123'], ['init', '123'],
        ...events.map(({ meta }) => ['track', meta.name, meta.params, meta.options]),
    ]);
});
