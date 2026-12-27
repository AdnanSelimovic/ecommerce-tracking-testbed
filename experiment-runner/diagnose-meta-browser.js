// Isolated browser diagnostic. Never forward conversion requests or create
// Laravel records. Only the public SDK and its Pixel configuration load live.
import { chromium } from '@playwright/test';
import { createHash, randomUUID } from 'node:crypto';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import { NetworkObserver } from './network-observer.js';

const pixel = process.env.META_PIXEL_ID;
if (!/^\d+$/.test(pixel ?? '')) throw new Error('Set the public META_PIXEL_ID.');
const origin = 'http://ecommerce-tracking.test';
const source = await readFile('resources/js/client-tracking.js', 'utf8');
const digest = (value) => createHash('sha256').update(value).digest('hex');
const directory = 'storage/app/research/playwright/meta-diagnostic-' + randomUUID();
await mkdir(directory);
const modes = {
    shell: { headless: true },
    headed: { headless: false },
    unified: { headless: true, channel: 'chromium' },
};
const names = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'Purchase'];
const paths = ['/products/testbed-wireless-headphones', '/cart', '/checkout', '/orders/diagnostic'];

async function trial(mode, index) {
    const browser = await chromium.launch(modes[mode]);
    try {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const page = await context.newPage();
        const ids = names.map(() => randomUUID());
        const observer = new NetworkObserver(context, ids);
        const evidence = { mode, index, version: browser.version(), started: new Date(), source_sha256: digest(source), actions: [] };
        let action;
        page.on('pageerror', () => action.errors++);
        page.on('console', (msg) => { if (msg.type() === 'warning') action.warnings++; });
        await context.route('**/*', async (route) => {
            const request = route.request();
            const url = new URL(request.url());
            const row = action;
            const sdk = url.pathname === '/en_US/fbevents.js';
            const config = url.pathname === '/signals/config/' + pixel;
            if (url.origin === 'https://connect.facebook.net' && (sdk || config)
                && request.method() === 'GET' && request.resourceType() === 'script') {
                const response = await route.fetch({ maxRedirects: 0 });
                row[sdk ? 'sdk' : 'config'] = { status: response.status(), sha256: digest(await response.body()) };
                return route.fulfill({ response });
            }
            if (url.origin === origin && request.isNavigationRequest()) {
                return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Diagnostic</title><body></body>' });
            }
            if (url.origin === origin && url.pathname === '/diagnostic-control') row.control++;
            else if (url.hostname === 'www.facebook.com' && /^\/tr\/?$/.test(url.pathname)) row.pixelRequests++;
            else row.otherHosts.push(url.hostname);
            return route.fulfill({ status: 204 });
        });
        for (const [i, name] of names.entries()) {
            action = { name, errors: 0, warnings: 0, control: 0, pixelRequests: 0, otherHosts: [] };
            evidence.actions.push(action);
            await page.goto(origin + paths[i]);
            await page.evaluate(({ pixel, name, id, i }) => {
                window.calls = 0;
                window.addEventListener('testbed:client-tracking-dispatch', () => window.calls++);
                const params = { currency: 'EUR', value: 129, content_type: 'product', contents: [{ id: '1', quantity: 1, item_price: 129 }] };
                if (i >= 2) params.num_items = 1;
                window.testbedClientTracking = {
                    config: { ga4: { enabled: false }, meta: { enabled: true, pixel_id: pixel } },
                    events: [{ ground_truth_event_id: id, meta: { name, params, options: { eventID: id } } }],
                };
                new Image().src = '/diagnostic-control';
            }, { pixel, name, id: ids[i], i });
            await page.addScriptTag({ content: source, type: 'module' });
            await page.waitForTimeout(10000);
            Object.assign(action, await page.evaluate(() => ({
                invocations: window.calls, sdkReady: typeof window.fbq?.callMethod === 'function',
                queueRemaining: window.fbq?.queue?.length, fbpPresent: document.cookie.includes('_fbp='),
                sdkEventCount: window.fbq?.getState?.()?.pixels?.[0]?.eventCount,
                visibility: document.visibilityState,
            })));
            action.observerMatches = observer.observations().filter((row) =>
                row.ground_truth_event_id === ids[i] && row.provider_event_name === name).length;
        }
        await writeFile(directory + '/' + index + '-' + mode + '.json', JSON.stringify(evidence, null, 2), { flag: 'wx' });
        console.log(index, mode, evidence.actions.map((a) => [a.invocations, a.pixelRequests, a.observerMatches]));
    } finally {
        await browser.close();
    }
}

console.log(directory);
for (const [index, mode] of ['shell', 'headed', 'unified', 'unified', 'headed', 'shell'].entries()) {
    await trial(mode, index);
}
