import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdir, readFile, rename, unlink, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { isDeepStrictEqual } from 'node:util';
import { digest, isUuid, protocol, protocolFor } from './comparative-evidence.js';

const require = createRequire(import.meta.url);
const root = join('storage', 'app', 'research', 'collections');
const browserFiles = ['browser-summary.json', 'browser-observations.json'];

export function schedule(mode, experiment) {
    const spec = protocolFor(experiment);
    const labels = Object.keys(spec.conditions);
    if (!['pilot', 'final'].includes(mode)) throw new Error('Choose --mode=pilot or --mode=final');
    return spec.round_shifts.slice(0, mode === 'pilot' ? 1 : spec.round_shifts.length).flatMap((shift, i) =>
        spec.first_round.map((offset, j) => {
            const label = labels[(offset + shift) % labels.length];
            return {
                schedule_position: labels.length * i + j + 1, round: i + 1, replication_index: i + 1,
                condition_label: label, ...spec.conditions[label],
            };
        }));
}

export function parseArgs(args) {
    const flags = new Map();
    for (const arg of args) {
        const match = /^--(?:(mode|batch-id|resume|experiment)=([a-zA-Z0-9][a-zA-Z0-9_-]{0,79})|(dry-run|execute))$/.exec(arg);
        const key = match?.[1] ?? match?.[3];
        if (!key || flags.has(key)) throw new Error('Invalid or repeated comparative option');
        flags.set(key, match[2] ?? true);
    }
    if (flags.has('dry-run') === flags.has('execute') || flags.has('batch-id') === flags.has('resume')
        || (flags.has('resume') && !flags.has('execute'))) {
        throw new Error('Specify --batch-id with --dry-run or --execute. Use --resume only with --execute.');
    }
    return { id: flags.get('batch-id') ?? flags.get('resume'), mode: flags.get('mode'),
        experiment: flags.get('experiment'), dry: flags.has('dry-run'), resume: flags.has('resume') };
}

function revision() {
    const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).trim();
    return { git_commit: git('rev-parse', 'HEAD'), git_dirty: git('status', '--porcelain') !== '',
        node_version: process.version, playwright_version: require('@playwright/test/package.json').version };
}

export function plan(options, build) {
    const spec = protocolFor(options.experiment);
    return {
        experiment_family: protocol.family, collection_role: 'comparative_' + options.mode,
        batch_id: options.id, ...build, protocol_version: spec.version, fixed_conditions: spec.fixed,
        runs: schedule(options.mode, options.experiment).map((slot) => ({ ...slot, status: 'planned' })),
    };
}

function assertBuild(options, build) {
    if (build.playwright_version !== protocol.fixed.playwright_version || (options.mode === 'final' && build.git_dirty)) {
        throw new Error('Playwright version mismatch or dirty final working tree');
    }
}

function artisan(args, timeout = 30000) {
    const result = spawnSync('php', ['artisan', ...args], { encoding: 'utf8', timeout, windowsHide: true });
    let body;
    try { body = JSON.parse(result.stdout); } catch { throw new Error('Missing Laravel evidence'); }
    if (result.error || (result.status !== 0 && !body?.issue)) throw new Error('Laravel command failed');
    return body;
}

const live = {
    revision, root,
    verifyExtension: async () => (await import('./ubol.js')).verifyPackage(),
    check: (id, experiment) => artisan(['research:comparative-check', id, ...(experiment ? ['--experiment=' + experiment] : [])]),
    browser: async (...args) => (await import('./comparative-browser.js')).runBrowser(...args),
    server: (slot, id, inspectOnly) => artisan(['research:comparative-process', slot.run_id, id,
        String(slot.schedule_position), ...(inspectOnly ? ['--inspect-only'] : [])],
        (protocol.fixed.worker_horizon_seconds + 30) * 1000),
};

function checkPrefix(batch, config) {
    const prefix = batch.runs.filter((slot) => slot.status === 'completed');
    if (!config.fingerprint || !config.destinations?.meta || !config.destinations?.ga4
        || batch.configuration !== config.fingerprint || config.runs.length !== prefix.length
        || prefix.some((slot, i) => {
            const row = config.runs[i];
            return row.position !== i + 1 || row.id !== slot.run_id || row.status !== 'completed'
                || row.family !== protocol.family || row.role !== batch.collection_role
                || row.revision !== batch.git_commit || row.configuration !== batch.configuration;
        })) throw new Error('Local batch history or configuration differs from manifest');
}

async function hashes(directory) {
    return Promise.all(browserFiles.map(async (name) => digest(await readFile(join(directory, name)))));
}

async function persist(path, batch) {
    const record = { ...batch, checksum: digest(JSON.stringify(batch)) };
    await writeFile(path + '.tmp', JSON.stringify(record, null, 2) + '\n', { flag: 'wx' });
    await rename(path + '.tmp', path);
}

async function resumeBatch(path, expected) {
    const { checksum, ...batch } = JSON.parse(await readFile(path, 'utf8'));
    if (checksum !== digest(JSON.stringify(batch)) || batch.runs.length !== expected.runs.length
        || !isDeepStrictEqual({ ...batch, runs: [] }, { ...expected, created_at: batch.created_at, runs: [] })) {
        throw new Error('Manifest damaged or incompatible with frozen configuration');
    }
    const seen = new Set();
    let planned = false;
    for (const [i, slot] of batch.runs.entries()) {
        const original = expected.runs[i];
        if (isDeepStrictEqual(slot, original)) {
            planned = true;
            continue;
        }
        if (planned || slot.status !== 'completed' || !isUuid(slot.run_id) || seen.has(slot.run_id)
            || Object.keys(original).some((key) => key !== 'status' && slot[key] !== original[key])
            || slot.artifact_directory !== join(expected.batch_id, slot.run_id)
            || slot.browser?.issues?.length !== 0 || slot.server?.issue !== null
            || !isDeepStrictEqual(slot.artifact_hashes, await hashes(join(path, '..', slot.run_id)))) {
            throw new Error('Attempted, interrupted, failed or inconsistent position. Automatic replay refused.');
        }
        seen.add(slot.run_id);
    }
    return batch;
}

export async function collect(args, deps = live) {
    const options = parseArgs(args);
    const build = deps.revision();
    const expected = plan(options, build);
    if (options.dry) return expected; // No directories, Laravel, browser imports, queues or network.
    assertBuild(options, build);
    if (options.experiment === 'e1') await deps.verifyExtension();
    const directory = join(deps.root, options.id);
    const path = join(directory, 'manifest.json');
    const lock = join(directory, '.collecting');
    if (!options.resume) {
        await mkdir(deps.root, { recursive: true });
        await mkdir(directory); // Exclusive batch name, even if the previous manifest is missing.
    }
    await writeFile(lock, String(process.pid), { flag: 'wx' });
    try {
        let config = deps.check(options.id, options.experiment);
        expected.configuration = config.fingerprint;
        const batch = options.resume ? await resumeBatch(path, expected)
            : { ...expected, created_at: new Date().toISOString() };
        checkPrefix(batch, config);
        if (!options.resume) await persist(path, batch);
        for (const slot of batch.runs.filter((s) => s.status === 'planned')) {
            // A requested pause takes effect only between complete sessions.
            if (existsSync(join(directory, 'PAUSE'))) break;
            if (!isDeepStrictEqual(build, deps.revision())) throw new Error('Build changed before position');
            slot.status = 'attempting';
            slot.started_at = new Date().toISOString();
            await persist(path, batch);
            let stage = 'browser';
            try {
                const metadata = {
                    ...batch.fixed_conditions, ...build, experiment_family: protocol.family, collection_role: batch.collection_role,
                    collection_batch_id: options.id, configuration: batch.configuration, provider: slot.provider,
                    condition_label: slot.condition_label, replication_index: slot.round, schedule_position: slot.schedule_position,
                };
                if (options.experiment === 'e2') {
                    for (const key of ['privacy_mode', 'consent_mode', 'javascript_enabled']) metadata[key] = slot[key];
                }
                slot.browser = await deps.browser(slot, metadata, config.destinations[slot.provider], async (id) => {
                    if (!isUuid(id) || batch.runs.some((s) => s.run_id === id)) throw new Error('Invalid run ID');
                    slot.run_id = id;
                    slot.artifact_directory = join(options.id, id);
                    await persist(path, batch);
                    return join(directory, id);
                });
                await persist(path, batch);
                stage = 'revision';
                if (!isDeepStrictEqual(build, deps.revision())) throw new Error('Revision drift');
                stage = 'server';
                const broken = slot.browser.issues.length > 0;
                if (slot.run_id) slot.server = deps.server(slot, options.id, broken);
                if (broken || !slot.run_id) {
                    stage = 'browser';
                    throw new Error('Browser integrity');
                }
                if (slot.server.issue !== null || slot.server.remaining_jobs !== 0
                    || slot.server.dispatches.length !== (slot.tracking_mode === 'server_augmented' && slot.server_expectation !== 'consent_denied' ? 4 : 0)
                    || slot.server.dispatches.some((d, i) => d.event_id !== slot.browser.events[i].event_id
                        || d.provider !== slot.provider || !['failed', 'endpoint_accepted'].includes(d.status))) {
                    throw new Error('Server integrity');
                }
                stage = 'artifacts';
                slot.artifact_hashes = await hashes(join(directory, slot.run_id));
                stage = 'configuration';
                slot.status = 'completed';
                config = deps.check(options.id, options.experiment);
                checkPrefix(batch, config);
                if (!isDeepStrictEqual(build, deps.revision())) throw new Error('Build changed');
            } catch {
                slot.status = 'failed';
                slot.infrastructure_failure = stage;
            }
            slot.finished_at = new Date().toISOString();
            await persist(path, batch);
            if (slot.status === 'failed') throw new Error('Stopped at position ' + slot.schedule_position + ' during ' + stage);
        }
        return batch;
    } finally {
        await unlink(lock);
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    collect(process.argv.slice(2)).then((batch) => {
        console.log(JSON.stringify(batch.created_at ? {
            batch_id: batch.batch_id, completed: batch.runs.filter((s) => s.status === 'completed').length,
            planned: batch.runs.filter((s) => s.status === 'planned').length,
        } : batch, null, 2));
    }).catch((error) => {
        console.error(error.message);
        process.exitCode = 1;
    });
}
