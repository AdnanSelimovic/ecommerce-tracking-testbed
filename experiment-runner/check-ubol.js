// Standalone, loopback-only engineering check. No storefront, Laravel, or tracking URLs.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { ControlledNetworkPolicy } from './network-policy.js';
import { openE1 } from './ubol.js';

const hits = [];
const server = createServer((req, res) => {
    hits.push(req.url);
    if (req.url === '/') {
        res.setHeader('Content-Type', 'text/html');
        res.end('<link rel="icon" href="data:,"><script src="/neutral.js"></script><script src="/ads/targeted"></script>');
    } else {
        res.setHeader('Content-Type', 'application/javascript');
        res.end(req.url === '/neutral.js' ? 'window.neutral = true;' : 'window.target = true;');
    }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;

async function check(mode) {
    const session = await openE1(mode, true);
    const { context, dashboard } = session;
    const actual = mode === 'actual';
    try {
        hits.length = 0;
        const policy = new ControlledNetworkPolicy(mode === 'controlled' ? mode : 'none');
        const failures = [];
        let external = 0;
        context.on('requestfailed', request => failures.push(request));
        await context.route('**/*', route => {
            if (new URL(route.request().url()).origin === origin) return policy.handle(route);
            external++;
            return route.abort();
        });
        const page = await context.newPage();
        const url = origin + '/ads/targeted';
        if (actual) {
            const match = await dashboard.evaluate(({ url, origin }) => chrome.declarativeNetRequest
                .testMatchOutcome({ url, initiator: origin, method: 'get', type: 'script' }), { url, origin });
            assert.ok(match.matchedRules.some(r => r.rulesetId === 'easylist' && r.ruleId === 465));
        }
        await page.goto(origin);
        assert.deepEqual(await page.evaluate(() => [!!window.neutral, !!window.target]), [true, !actual]);
        assert.ok(hits.includes('/neutral.js'));
        assert.equal(hits.includes('/ads/targeted'), !actual);
        assert.equal(failures.length, actual ? 1 : 0);
        if (actual) {
            assert.equal(failures[0].url(), url);
            assert.equal(failures[0].failure().errorText, 'net::ERR_BLOCKED_BY_CLIENT');
            assert.equal(policy.wasIntentionallyBlocked(failures[0]), false);
            assert.equal(policy.routedRequests.has(failures[0]), false);
        }
        assert.equal(await page.evaluate(() => localStorage.getItem('profile-check')), null);
        await page.evaluate(() => localStorage.setItem('profile-check', 'used'));
        assert.equal(await session.verify(), session.activation);
        assert.equal(external, 0);
        console.log(mode, { neutral: 'loaded', target: actual ? 'blocked before route (EasyList 465)' : 'loaded', external });
    } finally {
        await context.close();
    }
}

try {
    for (const mode of ['none', 'actual', 'controlled']) await check(mode);
} finally {
    server.close();
}
