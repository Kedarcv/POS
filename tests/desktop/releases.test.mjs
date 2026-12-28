// node --test tests/desktop/
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { build } from '../../tools/publish-update.mjs';

const releases = createRequire(import.meta.url)('../../electron/releases.cjs');
const pair = crypto.generateKeyPairSync('ed25519');

function write(root, files) {
    for (const [name, text] of Object.entries(files)) {
        fs.mkdirSync(path.dirname(path.join(root, name)), { recursive: true });
        fs.writeFileSync(path.join(root, name), text);
    }
}

function setUp() {
    const box = fs.mkdtempSync(path.join(os.tmpdir(), 'releases-'));
    const s = { source: path.join(box, 'source'), out: path.join(box, 'out'), dataDir: path.join(box, 'data'), installedDir: path.join(box, 'installed'), asked: [] };
    const files = { 'app/a.php': 'a1', 'app/b.php': 'b1', 'public/index.php': 'i', 'vendor/autoload.php': 'v', 'electron/main.cjs': 'm', spark: 's', 'preload.php': 'p', 'composer.json': '{}' };
    write(s.source, files);
    write(s.installedDir, { ...files, 'release.json': '{"version":100}' });
    fs.mkdirSync(s.out, { recursive: true });
    fs.mkdirSync(s.dataDir, { recursive: true });
    s.publish = (version, change = {}, key = pair.privateKey) => { write(s.source, change); return build(s.source, s.out, version, key); };
    s.get = async (url) => { s.asked.push(url); return fs.readFileSync(path.join(s.out, url.replace('https://x/updates/', ''))); };
    s.fetch = (runningRoot = s.installedDir) => releases.fetchUpdate({ server: 'https://x', publicKey: pair.publicKey, dataDir: s.dataDir, installedDir: s.installedDir, runningRoot, get: s.get });
    s.choose = () => releases.choose(s.dataDir, s.installedDir);
    return s;
}

test('fetches only what changed, then runs it and keeps it', async () => {
    const s = setUp();
    assert.equal(s.choose().version, 100);
    s.publish(200, { 'app/a.php': 'a2' });
    assert.equal(await s.fetch(), 200);
    assert.equal(s.asked.filter((u) => u.includes('/files/')).length, 1);
    const run = s.choose();
    assert.deepEqual([run.version, run.isNew], [200, true]);
    assert.equal(fs.readFileSync(path.join(run.root, 'app/a.php'), 'utf-8'), 'a2');
    releases.confirm(s.dataDir, 200);
    for (let i = 0; i < 5; i++) assert.deepEqual([s.choose().version, s.choose().isNew], [200, false]);
    assert.equal(await s.fetch(run.root), null);
});

test('leaves out files the new version no longer has, and uploads', async () => {
    const s = setUp();
    fs.rmSync(path.join(s.source, 'app/b.php'));
    s.publish(200, { 'public/uploads/secret.jpg': 'x' });
    await s.fetch();
    const { root } = s.choose();
    assert.ok(!fs.existsSync(path.join(root, 'app/b.php')));
    assert.ok(!fs.existsSync(path.join(root, 'public/uploads')));
});

test('goes back after an update fails, and does not fetch it again', async () => {
    const s = setUp();
    s.publish(200);
    await s.fetch();
    s.choose();
    releases.confirm(s.dataDir, 200);
    s.publish(300, { 'app/a.php': 'broken' });
    await s.fetch(path.join(s.dataDir, 'releases/200'));
    assert.equal(s.choose().version, 300);
    releases.giveUp(s.dataDir, 300);
    assert.deepEqual([s.choose().version, s.choose().isNew], [200, false]);
    assert.equal(await s.fetch(path.join(s.dataDir, 'releases/200')), null);
    s.publish(400, { 'app/a.php': 'fixed' });
    assert.equal(await s.fetch(path.join(s.dataDir, 'releases/200')), 400);
    assert.equal(s.choose().version, 400);
});

test('gives up an update that crashes without a word', async () => {
    const s = setUp();
    s.publish(200);
    await s.fetch();
    assert.deepEqual([s.choose().version, s.choose().version, s.choose().version, s.choose().version], [200, 200, 100, 100]);
});

test('a newer installer wins over an older update', async () => {
    const s = setUp();
    s.publish(200);
    await s.fetch();
    releases.confirm(s.dataDir, 200);
    write(s.installedDir, { 'release.json': '{"version":250}' });
    assert.deepEqual([s.choose().version, s.choose().isInstalled], [250, true]);
});

test('refuses another signature, a changed list and older versions', async () => {
    const s = setUp();
    s.publish(200, {}, crypto.generateKeyPairSync('ed25519').privateKey);
    await assert.rejects(s.fetch(), /not signed/);
    s.publish(200);
    const file = path.join(s.out, 'latest.json');
    const envelope = JSON.parse(fs.readFileSync(file, 'utf-8'));
    envelope.manifest = Buffer.from(Buffer.from(envelope.manifest, 'base64').toString().replace('200', '900')).toString('base64');
    fs.writeFileSync(file, JSON.stringify(envelope));
    await assert.rejects(s.fetch(), /not signed/);
    s.publish(50);
    assert.equal(await s.fetch(), null);
    assert.equal(s.choose().version, 100);
});

test('refuses names that leave the folder, even when signed', () => {
    for (const name of ['app/../../evil', '../evil', 'app\\..\\evil', '/app/x', 'app/x:y', '.env', 'app//x']) {
        const manifest = Buffer.from(JSON.stringify({ version: 1, files: { [name]: ['a'.repeat(64), 1] } }));
        const envelope = { manifest: manifest.toString('base64'), signature: crypto.sign(null, manifest, pair.privateKey).toString('base64') };
        assert.throws(() => releases.readManifest(envelope, pair.publicKey), /not allowed/, name);
    }
});

test('a damaged or missing file is never used, and the next try carries on', async () => {
    const s = setUp();
    s.publish(200, { 'app/a.php': 'a2', 'app/c.php': 'c2' });
    const sha = crypto.createHash('sha256').update('c2').digest('hex');
    const file = path.join(s.out, 'files', sha.slice(0, 2), sha);
    fs.writeFileSync(file, 'xx');
    await assert.rejects(s.fetch(), /damaged/);
    assert.equal(s.choose().version, 100);
    fs.rmSync(file);
    await assert.rejects(s.fetch());
    fs.writeFileSync(file, 'c2');
    s.asked.length = 0;
    assert.equal(await s.fetch(), 200);
    assert.equal(s.asked.filter((u) => u.includes('/files/')).length, 1);
    assert.equal(s.choose().version, 200);
});
