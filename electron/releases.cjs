// Which version of the program this computer runs, and how newer ones get here.
//
// The installed copy never changes. Updates from the server are kept beside it,
// in <userData>/releases/<version>, and the newest good one is started. An
// update that does not start twice, or fails while starting, is set aside and
// the previous version runs again.
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const MAX_STARTS = 2;
const MAX_FILES = 30000;
const MAX_FILE = 64 * 1024 * 1024;
const PARALLEL = 8;
const ALLOWED = /^(app|public|vendor|electron)\/|^(spark|preload\.php|composer\.json)$/;

const releasesDir = (dataDir) => path.join(dataDir, 'releases');
const stateFile = (dataDir) => path.join(releasesDir(dataDir), 'state.json');

function readJson(file, fallback) {
    try {
        return JSON.parse(fs.readFileSync(file, 'utf-8'));
    } catch {
        return fallback;
    }
}

function readState(dataDir) {
    const state = readJson(stateFile(dataDir), {});
    return { current: 0, confirmed: 0, starts: 0, ...state, bad: Array.isArray(state.bad) ? state.bad : [] };
}

function writeState(dataDir, state) {
    fs.mkdirSync(releasesDir(dataDir), { recursive: true });
    const file = stateFile(dataDir);
    fs.writeFileSync(`${file}.new`, JSON.stringify(state), 'utf-8');
    fs.renameSync(`${file}.new`, file);
}

const versionIn = (folder) => Number(readJson(path.join(folder, 'release.json'), {}).version) || 0;

const isUsable = (dataDir, version, installedVersion, bad) =>
    version > installedVersion && !bad.includes(version) && versionIn(path.join(releasesDir(dataDir), String(version))) === version;

// Decide what to start. Counts the attempt, so a version that hangs or
// crashes the app is given up as well.
function choose(dataDir, installedDir) {
    const installedVersion = versionIn(installedDir);
    const state = readState(dataDir);
    const installed = { version: installedVersion, root: installedDir, isInstalled: true, isNew: false };

    let version = state.current;
    if (isUsable(dataDir, version, installedVersion, state.bad) && version !== state.confirmed) {
        state.starts += 1;
        if (state.starts > MAX_STARTS) state.bad.push(version);
        writeState(dataDir, state);
    }
    if (!isUsable(dataDir, version, installedVersion, state.bad)) version = state.confirmed;
    if (!isUsable(dataDir, version, installedVersion, state.bad)) return installed;

    return { version, root: path.join(releasesDir(dataDir), String(version)), isInstalled: false, isNew: version !== state.confirmed };
}

// This version started properly. Older ones are no longer needed, except the
// one before it.
function confirm(dataDir, version) {
    const state = readState(dataDir);
    if (state.confirmed === version) return;
    const keep = [version, state.current, state.confirmed].map(String);
    writeState(dataDir, { ...state, confirmed: version, starts: 0 });
    for (const name of fs.readdirSync(releasesDir(dataDir))) {
        if (/^\d+$/.test(name) && !keep.includes(name)) fs.rmSync(path.join(releasesDir(dataDir), name), { recursive: true, force: true });
    }
}

function giveUp(dataDir, version) {
    const state = readState(dataDir);
    if (!state.bad.includes(version)) state.bad.push(version);
    writeState(dataDir, { ...state, starts: 0 });
}

// Only what was signed with the key on the maintainer's computer is accepted:
// whoever controls the server still cannot run a program of their own here.
function readManifest(envelope, publicKey) {
    const bytes = Buffer.from(String(envelope.manifest), 'base64');
    if (!crypto.verify(null, bytes, publicKey, Buffer.from(String(envelope.signature), 'base64'))) {
        throw new Error('The update is not signed by BeamLink');
    }
    const manifest = JSON.parse(bytes.toString('utf-8'));
    const files = Object.entries(manifest.files || {});
    if (!Number.isSafeInteger(manifest.version) || files.length === 0 || files.length > MAX_FILES) throw new Error('The update list is not valid');
    for (const [name, [sha, size]] of files) {
        const parts = name.split('/');
        if (!ALLOWED.test(name) || /[\\:*?"<>|\0]/.test(name) || parts.some((p) => p === '' || p === '.' || p === '..')
            || !/^[0-9a-f]{64}$/.test(sha) || !Number.isSafeInteger(size) || size < 0 || size > MAX_FILE) {
            throw new Error(`The update list has a file that is not allowed: ${name}`);
        }
    }
    return manifest;
}

const hashOf = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');

async function readIfSame(file, sha, size) {
    try {
        if ((await fs.promises.stat(file)).size !== size) return null;
        const bytes = await fs.promises.readFile(file);
        return hashOf(bytes) === sha ? bytes : null;
    } catch {
        return null;
    }
}

// Look for a newer version and get it ready for the next start. Unchanged
// files are copied from what is here already, so an update is small, and one
// that was interrupted carries on where it was.
async function fetchUpdate({ server, publicKey, dataDir, installedDir, runningRoot, get, log = () => {} }) {
    const state = readState(dataDir);
    const manifest = readManifest(JSON.parse((await get(`${server}/updates/latest.json`)).toString('utf-8')), publicKey);
    const have = Math.max(versionIn(installedDir), versionIn(runningRoot), state.bad.includes(state.current) ? 0 : state.current);
    if (manifest.version <= have || state.bad.includes(manifest.version)) return null;

    const target = path.join(releasesDir(dataDir), String(manifest.version));
    const part = `${target}.part`;
    fs.mkdirSync(part, { recursive: true });
    for (const name of fs.readdirSync(releasesDir(dataDir))) {
        if (name.endsWith('.part') && path.join(releasesDir(dataDir), name) !== part) fs.rmSync(path.join(releasesDir(dataDir), name), { recursive: true, force: true });
    }

    const queue = Object.entries(manifest.files);
    let downloaded = 0;
    const work = async () => {
        for (let next = queue.pop(); next; next = queue.pop()) {
            const [name, [sha, size]] = next;
            const file = path.join(part, name);
            if (await readIfSame(file, sha, size)) continue;
            let bytes = null;
            for (const folder of new Set([runningRoot, installedDir])) bytes = bytes || (await readIfSame(path.join(folder, name), sha, size));
            if (!bytes) {
                bytes = await get(`${server}/updates/files/${sha.slice(0, 2)}/${sha}`);
                if (bytes.length !== size || hashOf(bytes) !== sha) throw new Error(`${name} arrived damaged`);
                downloaded += 1;
            }
            await fs.promises.mkdir(path.dirname(file), { recursive: true });
            await fs.promises.writeFile(file, bytes);
        }
    };
    const results = await Promise.allSettled(Array.from({ length: PARALLEL }, work));
    const failed = results.find((r) => r.status === 'rejected');
    if (failed) throw failed.reason;

    fs.writeFileSync(path.join(part, 'release.json'), JSON.stringify({ version: manifest.version }), 'utf-8');
    fs.rmSync(target, { recursive: true, force: true });
    fs.renameSync(part, target);
    writeState(dataDir, { ...readState(dataDir), current: manifest.version, starts: 0 });
    log(`Update ${manifest.version} is ready: ${downloaded} of ${Object.keys(manifest.files).length} files were new`);
    return manifest.version;
}

module.exports = { choose, confirm, giveUp, fetchUpdate, readManifest, readState, versionIn };
