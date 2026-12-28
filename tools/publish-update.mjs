#!/usr/bin/env node
// Offers this version of the program to every shop computer. Each one fetches
// the files that changed and uses them from its next start.
//
//   node tools/publish-update.mjs root@server <folder with app, public, vendor>
//
// Signed with ~/.beamlink/update-signing.pem. Keep a copy of that file
// somewhere safe: without it the computers accept no more updates, and with it
// someone else could send them one.
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const { readManifest } = createRequire(import.meta.url)('../electron/releases.cjs');
const keyFile = path.join(os.homedir(), '.beamlink', 'update-signing.pem');
const publicFile = path.join(root, 'electron', 'update-key.pem');

function signingKey() {
    if (!fs.existsSync(keyFile)) {
        if (fs.existsSync(publicFile)) throw new Error(`The signing key is not on this computer (${keyFile}). The shop computers only accept updates signed with it.`);
        const pair = crypto.generateKeyPairSync('ed25519');
        fs.mkdirSync(path.dirname(keyFile), { recursive: true, mode: 0o700 });
        fs.writeFileSync(keyFile, pair.privateKey.export({ type: 'pkcs8', format: 'pem' }), { mode: 0o600, flag: 'wx' });
        fs.writeFileSync(publicFile, pair.publicKey.export({ type: 'spki', format: 'pem' }));
        console.log(`Made a signing key: ${keyFile}`);
    }
    return crypto.createPrivateKey(fs.readFileSync(keyFile));
}

// Never published: uploads, settings and anything else that belongs to one computer.
const SKIP = /(^|\/)(\.git|\.DS_Store|node_modules|tests?)(\/|$)|^public\/uploads\//;

export function build(source, out, version, key) {
    const files = {};
    const add = (name) => {
        const full = path.join(source, name);
        if (SKIP.test(name)) return;
        const stat = fs.statSync(full);
        if (stat.isDirectory()) return fs.readdirSync(full).forEach((child) => add(`${name}/${child}`));
        const bytes = fs.readFileSync(full);
        const sha = crypto.createHash('sha256').update(bytes).digest('hex');
        const copy = path.join(out, 'files', sha.slice(0, 2), sha);
        if (!fs.existsSync(copy)) {
            fs.mkdirSync(path.dirname(copy), { recursive: true });
            fs.writeFileSync(copy, bytes);
        }
        files[name] = [sha, bytes.length];
    };
    ['app', 'public', 'vendor', 'electron', 'spark', 'preload.php', 'composer.json'].forEach(add);
    const manifest = Buffer.from(JSON.stringify({ version, files }));
    const envelope = { manifest: manifest.toString('base64'), signature: crypto.sign(null, manifest, key).toString('base64') };
    readManifest(envelope, crypto.createPublicKey(key));
    fs.writeFileSync(path.join(out, 'latest.json'), JSON.stringify(envelope));
    return Object.keys(files).length;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    if (process.argv[2] === '--key') {
        signingKey();
        process.exit(0);
    }
    const [server, source] = process.argv.slice(2);
    if (!server || !source) throw new Error('Usage: node tools/publish-update.mjs root@server <folder>');
    const key = signingKey();
    if (crypto.createPublicKey(key).export({ type: 'spki', format: 'pem' }) !== fs.readFileSync(publicFile, 'utf-8')) throw new Error('The signing key does not belong to electron/update-key.pem.');
    const out = fs.mkdtempSync(path.join(os.tmpdir(), 'beamlink-update-'));
    const version = Math.floor(Date.now() / 1000);
    const count = build(source, out, version, key);
    fs.chmodSync(out, 0o755);
    const copy = (...args) => { if (spawnSync('rsync', ['-rlpz', ...args], { stdio: 'inherit' }).status !== 0) throw new Error('The update could not be copied to the server.'); };
    // The files first: a computer that sees the new list must find all of them.
    copy('--ignore-existing', `${out}/files`, `${server}:/opt/beamlink/updates/`);
    copy(`${out}/latest.json`, `${server}:/opt/beamlink/updates/`);
    fs.rmSync(out, { recursive: true, force: true });
    console.log(`Update ${version} is published (${count} files).`);
}
