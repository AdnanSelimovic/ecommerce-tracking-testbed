import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { EventEmitter } from 'node:events';
import { mkdtemp, mkdir, readFile, unlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { collect, parseArgs, schedule } from './collect-comparative.js';
import { assessBrowser, digest, protocol, trafficKind } from './comparative-evidence.js';
import { NetworkObserver } from './network-observer.js';
import { ControlledNetworkPolicy } from './network-policy.js';

const build = { git_commit: 'a'.repeat(40), git_dirty: false, node_version: process.version, playwright_version: '1.63.0' };
const planned = ['--batch-id=fixture', '--mode=pilot', '--execute'];
const resume = ['--resume=fixture', '--mode=pilot', '--execute'];
const events = Object.keys(protocol.events).map((event_name) => ({ event_id: randomUUID(), event_name }));

test('pilot and final have the frozen eight mappings, round balance and deterministic order', () => {
    for (const [mode, rounds] of [['pilot', 1], ['final', 10]]) {
        const rows = schedule(mode);
        assert.deepEqual(rows, schedule(mode));
        assert.equal(rows.length, rounds * 8);
        for (let round = 1; round <= rounds; round++) {
            const group = rows.filter((row) => row.round === round);
            assert.equal(group.map((s) => s.condition_label).sort().join(''), 'ABCDEFGH');
        }
        rows.forEach((slot, i) => {
            assert.equal(slot.schedule_position, i + 1);
            const label = slot.condition_label;
            assert.equal(slot.provider, 'ABCD'.includes(label) ? 'ga4' : 'meta');
            assert.equal(slot.tracking_mode, 'ACEG'.includes(label) ? 'client_only' : 'server_augmented');
            assert.equal(slot.blocking_mode, 'CDGH'.includes(label) ? 'controlled' : 'none');
        });
    }
    const rows = schedule('final');
    for (let offset = 0; offset < 8; offset++) {
        const labels = rows.slice(0, 64).filter((_, i) => i % 8 === offset).map((s) => s.condition_label);
        assert.equal(new Set(labels).size, 8);
    }
    const pairs = rows.slice(0, 64).flatMap((s, i) => i % 8 === 7 ? [] : [s.condition_label + rows[i + 1].condition_label]);
    assert.equal(new Set(pairs).size, 56);
});

test('dry runs cannot access the filesystem root, database, browser or worker', async () => {
    const deps = new Proxy({ revision: () => ({ ...build, git_dirty: true }) }, {
        get(target, key) { assert.equal(key, 'revision'); return target[key]; },
    });
    for (const mode of ['pilot', 'final']) {
        const batch = await collect(['--batch-id=offline', '--mode=' + mode, '--dry-run'], deps);
        assert.equal(batch.runs.length, mode === 'pilot' ? 8 : 80);
        assert.ok(batch.runs.every((s) => s.status === 'planned'));
    }
    for (const args of [[...planned, '--dry-run'], [...planned, '--resume=x'], [...planned, '--headed'],
        ['--batch-id=../bad', '--dry-run'], ['--resume=batch', '--dry-run']]) {
        assert.throws(() => parseArgs(args));
    }
    await assert.rejects(collect(['--mode=final', '--batch-id=x', '--execute'], deps), /dirty/);
});

function observe(provider, query, status, end = 'requestfinished', body = null) {
    const context = new EventEmitter();
    const observer = new NetworkObserver(context, events.map((e) => e.event_id));
    const host = provider === 'meta' ? 'www.facebook.com/tr/' : 'www.google-analytics.com/g/collect';
    const request = { url: () => 'https://' + host + '?' + query, method: () => 'POST',
        postData: () => body, failure: () => ({ errorText: 'net::ERR_ABORTED' }) };
    context.emit('request', request);
    if (status) context.emit('response', { request: () => request, status: () => status });
    if (end) context.emit(end, request);
    return observer.comparativeObservations(digest('right'))[0];
}

function audit(n) {
    return { page_checks: 4, routed_documents: 4, routed_tracker: n, traffic: { tracker: n } };
}

test('primary counts 204 with abort, strict counts only finishes, exact IDs and names are required', () => {
    const id = events[0].event_id;
    const q = 'tid=right&en=view_item&ep.testbed_event_id=' + id;
    const aborted = observe('ga4', 'tid=right', 204, 'requestfailed', q.slice(10));
    const assess = (rows) => assessBrowser({ provider: 'ga4', blocking_mode: 'none' }, events, rows, audit(rows.length));
    const partial = assess([aborted]);
    assert.deepEqual(partial.issues, []);
    assert.equal(partial.events[0].response, true);
    assert.equal(partial.events[0].strict, false);
    assert.equal(aborted.outcome, 'response_received_aborted');
    assert.equal(partial.events[1].response, false);
    const duplicate = assess([aborted, observe('ga4', q, 204)]);
    assert.equal(duplicate.events[0].qualifying, 2);
    assert.equal(duplicate.events.filter((e) => e.strict).length, 1);
    assert.ok(duplicate.review.includes('duplicate_transport'));
    const miss = assess([observe('ga4', q.replace('right', 'wrong'), 200),
        observe('ga4', q.replace('view_item', 'purchase'), 200), observe('ga4', q, 500),
        observe('ga4', q, null, 'requestfailed'), observe('ga4', q, null, null),
        observe('ga4', q.replace('ep.testbed_event_id', 'dl'), 200),
        observe('ga4', q + '&ep.testbed_event_id=' + id, 200)]);
    assert.equal(miss.unmatched, 2);
    assert.equal(miss.events[0].response, false);
    assert.deepEqual(miss.issues, []);
});

test('Meta diagnostic is visible independently, never counts as a transport or fails the funnel', () => {
    const q = 'id=right&ev=ViewContent&eid=' + events[0].event_id;
    const row = observe('meta', q, 200);
    const slot = { provider: 'meta', blocking_mode: 'none' };
    const evidence = audit(1);
    const kind = trafficKind('https://connect.facebook.net//log/error?private=data', 'meta');
    assert.equal(kind, 'meta_sdk_diagnostic');
    evidence.traffic[kind] = 1;
    evidence.traffic.unexpected = 1;
    const result = assessBrowser(slot, events, [row], evidence);
    assert.equal(result.events[0].response, true);
    assert.equal(result.audit.traffic.meta_sdk_diagnostic, 1);
    assert.ok(result.review.includes('unexpected_external_traffic'));
    assert.deepEqual(result.issues, []);
    for (const query of [q + '&id=wrong', q + '&ev=Purchase', q + '&eid=other']) {
        assert.equal(assessBrowser(slot, events, [observe('meta', query, 200)], evidence).events[0].response, false);
    }
});

test('routing targets the selected provider only and flags incorrect manipulation or missing instrumentation', async () => {
    for (const slot of schedule('pilot')) {
        const policy = new ControlledNetworkPolicy(slot.blocking_mode, slot.provider);
        for (const [provider, url] of [['ga4', 'https://www.google-analytics.com/g/collect'], ['meta', 'https://www.facebook.com/tr/']]) {
            const request = { url: () => url };
            await policy.handle({ request: () => request, continue() {}, abort() {} });
            assert.equal(policy.wasIntentionallyBlocked(request), slot.blocking_mode === 'controlled' && slot.provider === provider);
        }
    }
    const slot = protocol.conditions.H;
    const loader = { provider: 'meta', layer: 'network', resource_kind: 'script',
        outcome: 'blocked_by_client', metadata: { policy_decision: 'block' } };
    assert.deepEqual(assessBrowser(slot, events, [loader], audit(1)).issues, []);
    assert.ok(assessBrowser(slot, events, [{ ...loader, outcome: 'finished' }], audit(1)).issues.includes('blocking_policy'));
    assert.ok(assessBrowser(slot, events, [{ ...loader, provider: 'ga4' }], audit(1)).issues.includes('foreign_provider'));
    assert.ok(assessBrowser(slot, events, [], { ...audit(0), page_checks: 3 }).issues.includes('instrumentation'));
    assert.ok(assessBrowser(slot, events.slice(1), [], audit(0)).issues.includes('ground_truth'));
});

async function fixture() {
    const root = await mkdtemp(join(tmpdir(), 'comparative-test-'));
    const runs = [];
    const deps = {
        root, revision: () => build,
        check: () => ({ fingerprint: 'config', destinations: { ga4: 'a', meta: 'b' }, runs }),
        browser: async (slot, metadata, destination, registered) => {
            const id = randomUUID();
            const dir = await registered(id);
            await mkdir(dir);
            for (const file of ['browser-summary.json', 'browser-observations.json']) await writeFile(join(dir, file), '{}');
            runs.push({ id, family: 'comparative', position: slot.schedule_position, status: 'completed',
                configuration: 'config', role: metadata.collection_role, revision: build.git_commit });
            return { issues: [], events };
        },
        server: (slot) => ({ issue: null, remaining_jobs: 0, dispatches: slot.tracking_mode === 'client_only' ? []
            : events.map(({ event_id }) => ({ event_id, provider: slot.provider, status: 'failed' })) }),
    };
    const path = join(root, 'fixture', 'manifest.json');
    return { deps, runs, path, manifest: async () => JSON.parse(await readFile(path)) };
}

test('resume continues a verified prefix only once, even with unsuccessful server delivery', async () => {
    const { deps, runs, manifest } = await fixture();
    const pause = join(deps.root, 'fixture', 'PAUSE');
    const browser = deps.browser;
    deps.browser = async (...args) => {
        await writeFile(pause, '');
        return browser(...args);
    };
    await collect(planned, deps);
    await unlink(pause);
    deps.browser = browser;
    const prefix = await manifest();
    assert.equal(prefix.runs[0].status, 'completed');
    assert.equal(prefix.runs[1].status, 'planned');
    await assert.rejects(collect(planned, deps), /EEXIST/);
    await collect(resume, deps);
    assert.equal((await manifest()).runs[0].run_id, prefix.runs[0].run_id);
    await collect(resume, deps);
    assert.equal(runs.length, 8);
    deps.revision = () => ({ ...build, git_commit: 'b'.repeat(40) });
    await assert.rejects(collect(resume, deps), /incompatible/);
    deps.revision = () => build;
    deps.check = () => ({ fingerprint: 'changed', runs });
    await assert.rejects(collect(resume, deps), /incompatible/);
});

test('an artifact change or a competing collector prevents replay', async () => {
    const { deps, runs } = await fixture();
    const batch = await collect(planned, deps);
    const lock = join(deps.root, 'fixture', '.collecting');
    await writeFile(lock, 'other collector');
    await assert.rejects(collect(resume, deps), /EEXIST/);
    await unlink(lock);
    await writeFile(join(deps.root, batch.runs[0].artifact_directory, 'browser-observations.json'), 'changed');
    await assert.rejects(collect(resume, deps), /inconsistent/);
    assert.equal(runs.length, 8);
});

test('failed and interrupted attempts are retained, corrupt manifests are never replaced', async () => {
    const { deps, runs, path, manifest } = await fixture();
    deps.server = () => ({ issue: 'queue_ownership', remaining_jobs: 5, dispatches: [] });
    await assert.rejects(collect(planned, deps), /server/);
    const batch = await manifest();
    assert.equal(batch.runs[0].server.issue, 'queue_ownership');
    assert.equal(batch.runs[0].status, 'failed');
    await assert.rejects(collect(resume, deps), /replay/);
    const { checksum, ...interrupted } = batch;
    interrupted.runs[0].status = 'attempting';
    await writeFile(path, JSON.stringify({ ...interrupted, checksum: digest(JSON.stringify(interrupted)) }));
    await assert.rejects(collect(resume, deps), /replay/);
    await writeFile(path, '{"runs":[]}');
    await assert.rejects(collect(resume, deps), /damaged/);
    assert.equal(runs.length, 1);
    assert.equal(await readFile(path, 'utf8'), '{"runs":[]}');
});
