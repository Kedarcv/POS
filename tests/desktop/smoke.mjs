// Runs the installed Windows app for real: first start, an update, and an
// update that does not work.
//   node tests/desktop/smoke.mjs "C:\bl\BeamLink POS.exe" <folder the app was built from>
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawn } from 'node:child_process';
import { build } from '../../tools/publish-update.mjs';

const [exe, source] = process.argv.slice(2);
const resources = path.join(path.dirname(exe), 'resources');
const dataDir = path.join(process.env.APPDATA, 'BeamLink POS');
const logFile = path.join(dataDir, 'logs', 'main.log');
const out = fs.mkdtempSync(path.join(os.tmpdir(), 'updates-'));
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const log = () => (fs.existsSync(logFile) ? fs.readFileSync(logFile, 'utf-8') : '');

// Updates of this test are signed with its own key.
const pair = crypto.generateKeyPairSync('ed25519');
const keyFile = path.join(resources, 'electron', 'update-key.pem');
if (!fs.existsSync(keyFile)) throw new Error('The installer has no update key');
fs.writeFileSync(keyFile, pair.publicKey.export({ type: 'spki', format: 'pem' }));

const server = http.createServer((request, response) => {
    const file = path.join(out, request.url.replace(/^\/updates\//, ''));
    if (request.url.startsWith('/updates/') && fs.existsSync(file)) return response.end(fs.readFileSync(file));
    response.statusCode = 404;
    response.end();
}).listen(0, '127.0.0.1');
await new Promise((done) => server.once('listening', done));

async function waitFor(what, from, minutes = 6) {
    for (const end = Date.now() + minutes * 60000; Date.now() < end; await sleep(1000)) {
        const text = log().slice(from);
        const found = text.match(what);
        if (found) return found;
        if (/STARTUP ERROR/.test(text) && !String(what).includes('Going back')) throw new Error(`The app did not start:\n${text.slice(-6000)}`);
    }
    throw new Error(`Never saw ${what}:\n${log().slice(-6000)}`);
}
const start = () => {
    const from = log().length;
    spawn(exe, [], { detached: true, stdio: 'ignore', env: { ...process.env, BEAMLINK_SERVER: `http://127.0.0.1:${server.address().port}`, BEAMLINK_FIRST_CHECK_MS: '3000' } }).unref();
    return from;
};
async function stop() {
    const from = log().length;
    execFileSync('taskkill', ['/IM', path.basename(exe)], { stdio: 'ignore' });
    await waitFor(/Shutdown complete/, from, 1);
    await sleep(4000);
}
async function page(address, port) {
    const response = await fetch(`http://127.0.0.1:${port}/${address}`);
    return { status: response.status, text: await response.text() };
}
function check(name, good, detail = '') {
    if (!good) throw new Error(`FAIL ${name} ${detail}`);
    console.log(`PASS ${name}`);
}

const installed = JSON.parse(fs.readFileSync(path.join(resources, 'release.json'), 'utf-8')).version;
const robots = path.join(source, 'public', 'robots.txt');
fs.writeFileSync(robots, 'update-one');
build(source, out, installed + 1, pair.privateKey);

let from = start();
await waitFor(/Startup complete/, from);
let port = (await waitFor(/Using http port (\d+)/, from))[1];
let login = await page('login', port);
check('the installed app starts and shows the login page', login.status === 200 && /name="username"/.test(login.text), `${login.status}`);
fs.writeFileSync(path.join(dataDir, 'public', 'uploads', 'print_jobs', 'design.png'), 'picture');
await waitFor(new RegExp(`Update ${installed + 1} is ready: (\\d+) of`), from);
// electron-builder leaves a few small files out of the installer; those come too.
check('only a few files were fetched', Number(log().slice(from).match(/is ready: (\d+) of/)[1]) <= 100, log().match(/Update \d+ is ready.*/)[0]);
await stop();

from = start();
await waitFor(/Startup complete/, from);
port = (await waitFor(/Using http port (\d+)/, from))[1];
check('the update runs', (await page('robots.txt', port)).text === 'update-one' && /first start of this update/.test(log().slice(from)));
login = await page('login', port);
check('the updated app shows the login page', login.status === 200 && /name="username"/.test(login.text));
check('uploads are still there', (await page('uploads/print_jobs/design.png', port)).text === 'picture');
check('the database was backed up first', fs.statSync(path.join(dataDir, 'writable', 'backup', `before-update-${installed + 1}.sql`)).size > 10000);
await stop();

fs.writeFileSync(path.join(source, 'app', 'Config', 'Paths.php'), '<?php this is broken');
fs.writeFileSync(robots, 'update-two');
build(source, out, installed + 2, pair.privateKey);
from = start();
await waitFor(new RegExp(`Update ${installed + 2} is ready`), from);
await stop();
from = start();
await waitFor(/Going back to the version before this update/, from);
const after = from + log().slice(from).indexOf('Going back');
await waitFor(/Startup complete/, after);
port = (await waitFor(/Using http port (\d+)/, after))[1];
check('a broken update is dropped and the last good one runs', (await page('robots.txt', port)).text === 'update-one');
await stop();
server.close();
console.log('All desktop checks passed');
process.exit(0);
