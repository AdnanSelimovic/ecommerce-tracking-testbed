import { chromium } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import { writeJson } from './artifacts.js';
import { LaravelControl } from './laravel-control.js';
import { ControlledNetworkPolicy } from './network-policy.js';
import { NetworkObserver } from './network-observer.js';
import { openE1 } from './ubol.js';
import { consentProfile } from './privacy-consent.js';
import { runScenario } from './scenario.js';
import { assessBrowser, digest, isUuid, protocol, trafficKind } from './comparative-evidence.js';

export async function runBrowser(slot, metadata, destination, registered) {
    const fixed = protocol.fixed;
    const enabled = metadata.javascript_enabled;
    const denied = slot.browser_expectation === 'consent_denied';
    const audit = { traffic: {}, page_checks: 0, page_errors: 0, bad_config: 0,
        routed_documents: 0, routed_tracker: 0, policy_errors: 0 };
    const known = [];
    const calls = [];
    const e1 = metadata.experiment === 'e1';
    const actual = slot.blocking_mode === 'actual';
    if (actual && !e1) throw new Error('Invalid extension condition');
    const policy = new ControlledNetworkPolicy(actual ? 'none' : slot.blocking_mode, slot.provider);
    let browser, control, run, observer, directory, observations, assessment;
    let stage = 'launch';
    let events = [];
    const snapshot = () => [...calls, ...(observer?.comparativeObservations(destination) ?? [])];

    try {
        let context, session;
        if (e1) {
            session = await openE1(slot.blocking_mode);
            browser = context = session.context;
            metadata.ubol_activation = audit.ubol_activation = session.activation;
            audit.profile_checks = 1;
        } else {
            browser = await chromium.launch({ headless: false });
            if (browser.version() !== fixed.chromium_version) throw new Error('Browser version mismatch');
            context = await browser.newContext({ serviceWorkers: 'block', javaScriptEnabled: enabled });
        }
        stage = 'control';
        control = new LaravelControl(context.request, fixed.base_url);
        await control.bootstrap();
        run = await control.createRun({
            browser: fixed.browser, browser_version: browser.version(), consent_mode: metadata.consent_mode,
            privacy_mode: metadata.privacy_mode, tracking_mode: slot.tracking_mode, blocking_mode: slot.blocking_mode, metadata,
        });
        if (!isUuid(run.run_id)) throw new Error('Invalid run identifier');
        stage = 'registration';
        directory = await registered(run.run_id);
        await mkdir(directory);
        stage = 'instrumentation';
        observer = new NetworkObserver(context, known, policy, actual);
        context.on('request', (request) => {
            const kind = trafficKind(request.url(), slot.provider, destination);
            if (kind !== 'local') audit.traffic[kind] = (audit.traffic[kind] ?? 0) + 1;
        });
        await context.route('**/*', async (route) => {
            const request = route.request();
            const kind = trafficKind(request.url(), slot.provider, destination);
            if (kind === 'local' && request.resourceType() === 'document') audit.routed_documents++;
            if (kind === 'tracker') audit.routed_tracker++;
            const block = slot.blocking_mode === 'controlled' && kind === 'tracker';
            try {
                if ((!enabled || denied) && kind !== 'local') {
                    // Fail closed on attempted external traffic, even if it was never transmitted.
                    audit.policy_errors++;
                    return await route.abort();
                }
                const action = await policy.handle(route);
                if ((action === 'block') !== block) audit.policy_errors++;
            } catch {
                audit.policy_errors++;
            }
        });
        if (enabled) await context.exposeBinding('__testbedObserve', (_, detail, kind) => {
            calls.push({
                layer: 'js_invocation', resource_kind: kind, provider: detail.provider,
                ground_truth_event_id: detail.ground_truth_event_id, canonical_event_name: detail.canonical_event_name,
                provider_event_name: detail.provider_event_name, observed_at: detail.observed_at, outcome: detail.outcome ?? 'issued',
            });
        });
        if (enabled) await context.addInitScript(() => {
            window.addEventListener('testbed:client-tracking-dispatch', (e) => window.__testbedObserve(e.detail, 'event_transport'));
            window.addEventListener('testbed:client-tracking-loader', (e) => window.__testbedObserve(e.detail, 'script'));
            window.__testbedObserverReady = true;
        });
        const page = await context.newPage();
        page.on('pageerror', () => audit.page_errors++);
        stage = 'funnel';
        await runScenario(page, control, run.run_id, fixed.product_slug, fixed.observation_window_ms, async (page) => {
            if (session) {
                await session.verify();
                audit.profile_checks++;
            }
            // The HTML parser creates the nested marker only when scripting is disabled.
            if (!enabled) {
                if (await page.getByTestId('javascript-disabled').count() === 1) audit.page_checks++;
                return;
            }
            const check = await page.evaluate(({ provider, denied, consent }) => {
                const config = window.testbedClientTracking?.config;
                const ready = window.__testbedObserverReady && typeof window.__testbedObserve === 'function';
                if (denied) {
                    return { observed: ready, silent: !window.testbedClientTracking && !window.gtag && !window.fbq
                        && !window.__testbedMetaInitialised && !window.__testbedGa4Initialised };
                }
                const selected = config?.[provider];
                const other = config?.[provider === 'meta' ? 'ga4' : 'meta'];
                return {
                    observed: ready && (provider === 'meta' ? window.__testbedMetaInitialised : window.__testbedGa4Initialised),
                    selected: selected?.enabled && other?.enabled === false && (provider !== 'ga4'
                        || Object.entries(consent).every(([key, value]) => selected.consent?.[key] === value)),
                    id: selected?.measurement_id ?? selected?.pixel_id,
                };
            }, { provider: slot.provider, denied, consent: consentProfile(metadata.consent_mode) });
            if (check.observed) audit.page_checks++;
            if (denied ? !check.silent : !check.selected || !check.id || digest(check.id) !== destination) audit.bad_config++;
        });
        events = await control.events(run.run_id);
        known.push(...events.map((e) => e.event_id));
        observations = snapshot();
        assessment = assessBrowser(slot, events, observations, structuredClone(audit));
        stage = 'artifacts';
        await writeJson(directory, 'browser-observations.json', observations);
        await writeJson(directory, 'browser-summary.json', assessment);
        stage = 'ingestion';
        const receipt = await control.ingest(run.run_id, observations);
        if (receipt.inserted !== observations.length) throw new Error('Incomplete ingestion');
        stage = 'completion';
        const completed = await control.complete(run.run_id);
        if (completed.status !== 'completed') throw new Error('Incomplete run');
        return assessment;
    } catch {
        // Never forward a Playwright exception containing request details or control responses.
        if (run && isUuid(run.run_id)) {
            if (stage === 'funnel' || stage === 'instrumentation') {
                events = await control.events(run.run_id).catch(() => []);
                known.push(...events.map((e) => e.event_id));
                observations = snapshot();
                await writeJson(directory, 'partial-observations.json', observations).catch(() => {});
                await control.ingest(run.run_id, observations).catch(() => {});
            }
            await control.fail(run.run_id, 'Comparative apparatus failure: ' + stage).catch(() => {});
        }
        return { ...(assessment ?? { audit, events }), issues: [...(assessment?.issues ?? []), stage] };
    } finally {
        await browser?.close();
    }
}
