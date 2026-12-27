import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { LaravelControl } from './laravel-control.js';
import { NetworkObserver } from './network-observer.js';
import { ControlledNetworkPolicy } from './network-policy.js';
import { prepareArtifacts, writeJson } from './artifacts.js';
import { runScenario } from './scenario.js';
import { consentProfile } from './privacy-consent.js';
import { metaBrowserProblems } from './meta-validation.js';
import { ga4ControlCounts, unblockedProblems } from './unblocked-validation.js';

const require = createRequire(import.meta.url);
const playwrightVersion = require('@playwright/test/package.json').version;
const options = parseArgs(process.argv.slice(2));
const validation = options.metaValidation || options.ga4Validation;
const destinations = new Set();
const configResponses = [];
const baseUrl = (process.env.EXPERIMENT_BASE_URL ?? 'http://ecommerce-tracking.test').replace(/\/$/, '');
let browser;
let context;
let control;
let run;
let artifactDirectory;
let observer;
let policy;
let observationsIngested = false;
const jsObservations = [];
const knownUuids = [];
const externalRequests = new Map();

try {
    browser = await chromium.launch({ headless: !options.headed });
    const browserVersion = browser.version();
    context = await browser.newContext({ serviceWorkers: 'block', javaScriptEnabled: options.privacyMode !== 'javascript_disabled' }); // A new, non-persistent context is one ExperimentRun.
    if (validation) {
        // Count even pending requests, including transports outside the known
        // provider classifier. Never persist query strings, cookies or bodies.
        context.on('request', (request) => {
            const url = new URL(request.url());
            if (url.origin === new URL(baseUrl).origin) return;
            const path = url.pathname.replace(/^\/signals\/config\/[^/]+/, '/signals/config/:pixel');
            const key = [request.method(), url.hostname, path].join(' ');
            externalRequests.set(key, (externalRequests.get(key) ?? 0) + 1);
        });
        context.on('response', (response) => {
            const url = new URL(response.url());
            if (url.hostname === 'connect.facebook.net' && url.pathname.startsWith('/signals/config/')) {
                configResponses.push({ status: response.status(), matches: destinations.has(url.pathname.split('/')[3]) });
            }
        });
    }
    await context.exposeBinding('__testbedCaptureClientTracking', (_source, detail) => {
        if (validation && detail.destination) destinations.add(detail.destination);
        jsObservations.push({
            provider: detail.provider, layer: 'js_invocation', resource_kind: detail.resource_kind ?? 'event_transport',
            ground_truth_event_id: detail.ground_truth_event_id, canonical_event_name: detail.canonical_event_name,
            provider_event_name: detail.provider_event_name, outcome: detail.outcome ?? 'issued', observed_at: detail.observed_at,
            metadata: { page_url: detail.page_url },
        });
    });
    await context.addInitScript((checkDestination) => {
        window.addEventListener('testbed:client-tracking-dispatch', (event) => {
            const config = checkDestination && window.testbedClientTracking?.config[event.detail.provider];
            const destination = config?.pixel_id ?? config?.measurement_id;
            window.__testbedCaptureClientTracking({ ...event.detail, destination, page_url: window.location.href });
        });
        window.addEventListener('testbed:client-tracking-loader', (event) => {
            window.__testbedCaptureClientTracking({
                ...event.detail, page_url: window.location.href, resource_kind: 'script',
            });
        });
    }, Boolean(validation));
    control = new LaravelControl(context.request, baseUrl);
    await control.bootstrap();
    run = await control.createRun({
        tracking_mode: options.trackingMode,
        blocking_mode: options.blockingMode, privacy_mode: options.privacyMode, consent_mode: options.consentMode,
        browser: 'chromium', browser_version: browserVersion,
        metadata: metadata(browserVersion, options),
    });
    artifactDirectory = await prepareArtifacts(run.run_id);
    if (!validation) await context.tracing.start({ screenshots: true, snapshots: true });
    policy = new ControlledNetworkPolicy(options.blockingMode, options.metaValidation ? 'meta' : 'ga4');
    observer = new NetworkObserver(context, knownUuids, policy);
    await policy.install(context);
    const page = await context.newPage();
    await runScenario(page, control, run.run_id, options.productSlug, options.observationMs);
    const events = await control.events(run.run_id);
    knownUuids.push(...events.map((event) => event.event_id));
    const observations = collectedObservations();
    await control.ingest(run.run_id, observations);
    observationsIngested = true;
    await writeJson(artifactDirectory, 'browser-observations.json', observations);
    run = await control.complete(run.run_id);
    const summary = summarize(run, browserVersion, events, observations, artifactDirectory, options);
    if (options.metaValidation) {
        const names = (await context.cookies(baseUrl)).map((cookie) => cookie.name);
        summary.meta_cookies_present = { fbp: names.includes('_fbp'), fbc: names.includes('_fbc') };
        summary.meta_loader_blocks = observations.filter((row) => row.layer === 'network' && row.provider === 'meta'
            && row.resource_kind === 'script' && row.outcome === 'blocked_by_client').length;
        summary.browser_validation_problems = metaBrowserProblems(events, observations, summary.external_requests, options.pilot);
        if (['controlled', 'javascript_disabled'].includes(options.pilot) && Object.values(summary.meta_cookies_present).some(Boolean)) {
            summary.browser_validation_problems.push('Unexpected Meta cookie in restricted pilot.');
        }
    }
    if (options.ga4Validation || options.pilot === 'unblocked') {
        summary.meta_config_responses = configResponses;
        const provider = options.ga4Validation ? 'ga4' : 'meta';
        summary.browser_validation_problems = [
            ...(summary.browser_validation_problems ?? []),
            ...unblockedProblems(provider, events, observations, summary, destination()),
        ];
    }
    if (summary.browser_validation_problems?.length) process.exitCode = 1;
    await writeJson(artifactDirectory, 'run-summary.json', summary);
    console.log(JSON.stringify(summary, null, 2));
} catch (error) {
    const message = validation ? 'Engineering validation failed during the browser scenario or Laravel control request.'
        : error instanceof Error ? error.message : String(error);
    const observations = collectedObservations();
    if (artifactDirectory) {
        await writeJson(artifactDirectory, 'browser-observations.json', observations);
        if (context && !validation) {
            const page = context.pages()[0];
            if (page) await page.screenshot({ path: join(artifactDirectory, 'failure.png'), fullPage: true }).catch(() => {});
        }
    }
    if (control && run) {
        if (!observationsIngested) await control.ingest(run.run_id, observations).catch(() => {});
        await control.fail(run.run_id, message).catch(() => {});
    }
    console.error(`Experiment failed: ${message}`);
    process.exitCode = 1;
} finally {
    if (context && artifactDirectory && !validation) await context.tracing.stop({ path: join(artifactDirectory, 'trace.zip') }).catch(() => {});
    await context?.close().catch(() => {});
    await browser?.close().catch(() => {});
}

function destination() {
    return destinations.size === 1 ? [...destinations][0] : '';
}

function collectedObservations() {
    return [...jsObservations, ...(observer?.observations(options.ga4Validation ? destination() : null) ?? [])];
}

function parseArgs(args) {
    const metaValidation = args.includes('--meta-validation');
    const ga4Validation = args.includes('--ga4-validation');
    if (ga4Validation && args.some((arg) => arg !== '--ga4-validation' && !arg.startsWith('--tracking-mode='))) {
        throw new Error('GA4 validation accepts only --tracking-mode. Conditions are fixed.');
    }
    const pilots = args.filter((arg) => arg.startsWith('--pilot='));
    const pilot = pilots[0]?.slice('--pilot='.length);
    if (pilots.length && (!metaValidation || pilots.length !== 1 || !['controlled', 'javascript_disabled', 'unblocked'].includes(pilot))) {
        throw new Error('Select one Meta pilot condition, unblocked, controlled or javascript_disabled.');
    }
    if (metaValidation && args.some((arg) => arg !== '--meta-validation' && !arg.startsWith('--tracking-mode=') && !arg.startsWith('--pilot='))) {
        throw new Error('Meta validation accepts only --tracking-mode and --pilot. Conditions are fixed.');
    }
    const value = (prefix, fallback) => args.find((arg) => arg.startsWith(prefix))?.slice(prefix.length) ?? fallback;
    const trackingMode = value('--tracking-mode=', pilot ? 'server_augmented' : 'client_only');
    if (pilot && trackingMode !== 'server_augmented') throw new Error('Meta pilots require server augmentation.');
    if (!['client_only', 'server_augmented'].includes(trackingMode)) throw new Error('tracking mode must be client_only or server_augmented');
    const observationMs = Number(value('--observation-ms=', '10000'));
    if (!Number.isInteger(observationMs) || observationMs < 0 || observationMs > 60000) throw new Error('observation-ms must be an integer from 0 to 60000');
    const blockingMode = value('--blocking-mode=', 'none');
    if (!['none', 'controlled'].includes(blockingMode)) throw new Error('blocking mode must be none or controlled');
    const privacyMode = value('--privacy-mode=', 'standard'); if (!['standard','javascript_disabled'].includes(privacyMode)) throw new Error('privacy-mode must be standard or javascript_disabled');
    const consentMode = value('--consent-mode=', 'full'); if (!['full','partial','none'].includes(consentMode)) throw new Error('consent-mode must be full, partial, or none');
    if (metaValidation || ga4Validation) {
        return { metaValidation, ga4Validation, pilot, trackingMode, observationMs, consentMode, headed: true,
            blockingMode: pilot === 'controlled' ? 'controlled' : 'none',
            privacyMode: pilot === 'javascript_disabled' ? 'javascript_disabled' : 'standard',
            productSlug: 'testbed-wireless-headphones', batchId: null, conditionLabel: null, replication: null,
            schedulePosition: null, collectionRole: 'engineering_validation', experimentFamily: metaValidation ? 'meta_validation' : 'ga4_validation' };
    }
    return { trackingMode, blockingMode, observationMs, privacyMode, consentMode, headed: args.includes('--headed'), productSlug: value('--product-slug=', 'testbed-wireless-headphones'), batchId: value('--batch-id=', null), conditionLabel: value('--condition-label=', null), replication: value('--replication=', null), schedulePosition: value('--schedule-position=', null), collectionRole: value('--collection-role=', null), experimentFamily: value('--experiment-family=', null) };
}

function metadata(browserVersion, options) {
    return {
        playwright_version: playwrightVersion, node_version: process.version, platform: process.platform,
        architecture: process.arch, headed: options.headed, observation_window_ms: options.observationMs,
        product_slug: options.productSlug, privacy_mode: options.privacyMode, consent_mode: options.consentMode, consent_profile: consentProfile(options.consentMode), javascript_enabled: options.privacyMode !== 'javascript_disabled',
        service_workers: 'block', routing_enabled: true,
        routing_policy: options.metaValidation ? 'controlled-meta-routing-v1' : 'controlled-ga4-routing-v1',
        meta_pilot: options.pilot, git_commit: git('rev-parse', 'HEAD'), git_dirty: git('status', '--porcelain') !== '',
        collection_batch_id: options.batchId, collection_role: options.collectionRole, condition_label: options.conditionLabel,
        experiment_family: options.experimentFamily,
        replication_index: options.replication === null ? null : Number(options.replication), schedule_position: options.schedulePosition === null ? null : Number(options.schedulePosition),
        base_url: baseUrl, runner_version: '1.0.0', chromium_version: browserVersion,
    };
}

function git(...args) {
    try { return execFileSync('git', args, { encoding: 'utf8' }).trim(); } catch { return 'unavailable'; }
}

function summarize(run, browserVersion, events, observations, artifactDirectory, options) {
    const count = (provider, layer, kind) => observations.filter((item) => item.provider === provider && item.layer === layer && item.resource_kind === kind).length;
    return {
        run_id: run.run_id, status: run.status, browser: `chromium ${browserVersion}`, tracking_mode: options.trackingMode,
        blocking_mode: options.blockingMode, privacy_mode: options.privacyMode, consent_mode: options.consentMode, javascript_enabled: options.privacyMode !== 'javascript_disabled', service_workers: 'block', routing_enabled: true,
        ground_truth_event_count: events.length, ground_truth_event_names: events.map((event) => event.event_name), ga4_js_invocation_count: count('ga4', 'js_invocation', 'event_transport'),
        meta_js_invocation_count: count('meta', 'js_invocation', 'event_transport'),
        ga4_network_event_request_count: count('ga4', 'network', 'event_transport'),
        ...(options.ga4Validation ? ga4ControlCounts(observations) : {
            ga4_loader_finished_count: observations.filter((item) => item.provider === 'ga4' && item.resource_kind === 'script' && item.outcome === 'finished').length,
        }),
        ga4_controlled_block_count: observations.filter((item) => item.provider === 'ga4' && item.outcome === 'blocked_by_client').length,
        ga4_loader_block_count: observations.filter((item) => item.provider === 'ga4' && item.resource_kind === 'script' && item.outcome === 'blocked_by_client').length,
        ga4_event_transport_block_count: observations.filter((item) => item.provider === 'ga4' && item.resource_kind === 'event_transport' && item.outcome === 'blocked_by_client').length,
        ga4_uuid_correlated_network_count: observations.filter((item) => item.provider === 'ga4' && item.layer === 'network' && item.resource_kind === 'event_transport' && item.ground_truth_event_id).length,
        unmatched_ga4_request_count: observations.filter((item) => item.provider === 'ga4' && item.layer === 'network' && item.resource_kind === 'event_transport' && !item.ground_truth_event_id).length,
        meta_network_event_request_count: count('meta', 'network', 'event_transport'),
        meta_uuid_correlated_network_count: observations.filter((item) => item.provider === 'meta' && item.layer === 'network' && item.ground_truth_event_id).length,
        ...(validation ? { headed: options.headed, meta_pilot: options.pilot, external_requests: Object.fromEntries(externalRequests) } : {}),
        experiment_family: options.experimentFamily, collection_role: options.collectionRole, observation_window_ms: options.observationMs,
        unmatched_tracker_request_count: observations.filter((item) => item.layer === 'network' && item.resource_kind === 'event_transport' && !item.ground_truth_event_id).length,
        artifact_directory: artifactDirectory,
    };
}
