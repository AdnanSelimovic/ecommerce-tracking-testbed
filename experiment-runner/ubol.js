import { chromium } from '@playwright/test';
import { readFileSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import { digest, protocolFor } from './comparative-evidence.js';

const fixed = protocolFor('e1').fixed;
const root = resolve('storage/app/research/playwright/ubol', fixed.ubol_version);
const directory = join(root, 'unpacked');

// Official archive: https://github.com/uBlockOrigin/uBOL-home/releases/tag/2026.1228.1533
// Chromium builds a local index in _metadata. Hash every upstream file, not that cache.
export function verifyPackage() {
    const zip = join(root, 'uBOLite_' + fixed.ubol_version + '.chromium.zip');
    if (digest(readFileSync(zip)) !== fixed.ubol_sha256) throw new Error('Unexpected uBOL archive');
    const files = [];
    function walk(prefix) {
        for (const entry of readdirSync(join(directory, prefix), { withFileTypes: true })) {
            const path = prefix + entry.name;
            if (entry.isSymbolicLink()) throw new Error('Unexpected uBOL link');
            if (path === '_metadata/generated_indexed_rulesets') continue;
            if (entry.isDirectory()) walk(path + '/');
            else files.push(path);
        }
    }
    walk('');
    const tree = files.sort().map(path => path + ':' + digest(readFileSync(join(directory, path))) + '\n').join('');
    if (digest(tree) !== fixed.ubol_tree_sha256) throw new Error('Unexpected unpacked uBOL files');
}

// Read the extension's own dashboard data. Its message handler waits for initialization.
// No edits to extension code, permissions, filters or browser preferences.
async function readSettings(hostname) {
    const send = what => chrome.runtime.sendMessage({ what, hostname });
    const dnr = chrome.declarativeNetRequest;
    const manifest = chrome.runtime.getManifest();
    const lists = (await dnr.getEnabledRulesets()).sort();
    const defaults = await send('getDefaultConfig');
    const current = await send('getCurrentConfig');
    const user = await Promise.all(['getAllCustomFilters', 'getEffectiveUserRules', 'getImportedLists', 'getSandboxFilters'].map(send));
    const disabled = await Promise.all(lists.map(rulesetId => dnr.getDisabledRuleIds({ rulesetId })));
    const byId = (a, b) => String(a.id).localeCompare(String(b.id), 'en');
    const scripts = (await chrome.scripting.getRegisteredContentScripts()).sort(byId);
    const dynamic = (await dnr.getDynamicRules()).sort(byId);
    const session = (await dnr.getSessionRules()).sort(byId);
    return {
        version: manifest.version, mv: manifest.manifest_version, lists, defaults: defaults.rulesets.sort(),
        configured: current.enabledRulesets.sort(), developer: current.developerMode,
        broad: await chrome.permissions.contains({ origins: ['<all_urls>'] }),
        modes: await send('getFilteringModeDetails'), level: await send('getFilteringMode'),
        custom: user.some(x => x !== null && (!Array.isArray(x) || x.length !== 0)),
        disabled: disabled.flat().length,
        // Chromium assigns a fresh web-accessible redirect origin per profile.
        rules: JSON.stringify({ current, scripts, dynamic, session })
            .replaceAll(chrome.runtime.getURL('strictblock.html'), '<extension>/strictblock.html')
            .replaceAll(chrome.runtime.id, '<extension>'),
    };
}

export function verifySettings(state) {
    const modes = { none: [], basic: [], optimal: ['all-urls'], complete: [] };
    if (state.version !== fixed.ubol_version || state.mv !== 3 || !state.broad || state.level !== 2
        || !isDeepStrictEqual(state.modes, modes) || fixed.ubol_mode !== 'optimal'
        || state.custom !== false || state.developer !== false || state.disabled !== 0
        || ![state.lists, state.defaults, state.configured].every(ids => isDeepStrictEqual(ids, fixed.ubol_lists))
        || digest(state.rules) !== fixed.ubol_runtime_sha256) {
        throw new Error('uBOL readiness or configuration mismatch');
    }
}

// An empty userDataDir makes Playwright own a fresh temporary profile and its cleanup.
export async function openE1(mode, fixture = false) {
    const actual = mode === 'actual';
    if (actual) verifyPackage();
    const args = fixture ? ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'] : [];
    if (actual) args.push('--disable-extensions-except=' + directory, '--load-extension=' + directory);
    const context = await chromium.launchPersistentContext('', {
        headless: false, serviceWorkers: 'block', javaScriptEnabled: true, args,
    });
    try {
        if (context.browser().version() !== fixed.chromium_version) throw new Error('Unexpected Chromium version');
        let dashboard;
        if (actual) {
            const worker = context.serviceWorkers()[0] ?? await context.waitForEvent('serviceworker', { timeout: 10000 });
            const url = new URL(worker.url());
            if (url.protocol !== 'chrome-extension:' || url.pathname !== '/js/background.js') throw new Error('Unexpected worker');
            dashboard = await context.newPage();
            await dashboard.goto(new URL('/dashboard.html', url).href);
        }
        const verify = async () => {
            if (!actual) {
                if (context.serviceWorkers().length) throw new Error('Unexpected control worker');
                return 'absent';
            }
            const state = await dashboard.evaluate(readSettings, new URL(fixed.base_url).hostname);
            verifySettings(state);
            return fixed.ubol_runtime_sha256;
        };
        // The worker installs its dynamic and session rules asynchronously on first use.
        const deadline = Date.now() + 10000;
        let activation;
        while (!activation) {
            try {
                activation = await verify();
            } catch (error) {
                if (!actual || Date.now() >= deadline) throw error;
                await new Promise(resolve => setTimeout(resolve, 150));
            }
        }
        return { context, activation, verify, dashboard };
    } catch (error) {
        await context.close();
        throw error;
    }
}
