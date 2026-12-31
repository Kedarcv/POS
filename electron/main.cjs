const { app, BrowserWindow, Menu, Notification, dialog, shell, ipcMain, net: web, powerMonitor } = require('electron');
const path = require('path');
const { spawn } = require('child_process');
const fs = require('fs');
const net = require('net');
const http = require('http');

const beamlink = global.beamlink;
const waitOn = beamlink.require('wait-on');
const treeKill = beamlink.require('tree-kill');

let mainWindow = null;
let splashWindow = null;
let phpProcess = null;
let dbProcess = null;
let isQuitting = false;
let startupFailed = false;
let printJobSyncTimer = null;
let workerProcess = null;
let workerTimer = null;
let updateTimer = null;
let updateReady = false;

const PRINT_JOB_SYNC_INTERVAL_MS = 30000;
// Where a new install registers itself. The server still has to let it in.
const SERVER_ADDRESS = process.env.BEAMLINK_SERVER || 'https://beam-link.tech';
const WORKER_RESTART_MS = 30 * 1000;
const UPDATE_CHECK_MS = 30 * 60 * 1000;
const UPDATE_FIRST_CHECK_MS = Number(process.env.BEAMLINK_FIRST_CHECK_MS) || 60 * 1000;
const NIGHT_IDLE_SECONDS = 60 * 60;

const APP_NAME = 'BeamLink POS';

// Preferred ports; if taken we scan upwards for a free one.
const HTTP_PORT_START = 8080;
const DB_PORT_START = 3307;
let PORT = HTTP_PORT_START;
let DB_PORT = DB_PORT_START;

const isWin = process.platform === 'win32';
const exe = (name) => (isWin ? `${name}.exe` : name);

// Determine paths based on whether we are in dev or packaged mode
const isPackaged = app.isPackaged;
// The program itself may be an update; PHP and MariaDB come with the installer.
const rootPath = beamlink.root;
const binPath = path.join(beamlink.installedDir, 'installer', 'bin');

const mariadbDir = path.join(binPath, 'mariadb');
const phpDir = path.join(binPath, 'php');
const publicDir = path.join(rootPath, 'public');
const rewriteScript = path.join(rootPath, 'app', 'desktop_router.php');
const sparkScript = path.join(rootPath, 'spark');

// User data path (C:\Users\<user>\AppData\Roaming\BeamLink POS on Windows)
const dataDir = app.getPath('userData');
const dbDir = path.join(dataDir, 'db');
const logsDir = path.join(dataDir, 'logs');
const myIniPath = path.join(dataDir, 'my.ini');
const envPath = path.join(dataDir, '.env');
const settingsPath = path.join(dataDir, 'settings.json');
const preloadPath = path.join(__dirname, 'preload.cjs');

const phpBinary = path.join(phpDir, isWin ? 'php.exe' : path.join('bin', 'php'));
const mariadbdPath = path.join(mariadbDir, 'bin', isWin ? 'mariadbd.exe' : 'mysqld');
const mariadbPath = path.join(mariadbDir, 'bin', exe('mariadb'));
const mariadbAdminPath = path.join(mariadbDir, 'bin', exe('mariadb-admin'));

// Inject the environment variable so CodeIgniter knows where to look for .env and writable/
process.env.OSPOS_DATA_DIR = dataDir;
// Uploaded pictures and design files, outside the program so no update removes them.
const publicDataDir = path.join(dataDir, 'public');
process.env.OSPOS_PUBLIC_DATA = publicDataDir;

/* ------------------------------------------------------------------ *
 * Logging - everything lands in <userData>/logs so a shipped install
 * can be diagnosed without a terminal attached.
 * ------------------------------------------------------------------ */

let logStream = null;

function initLogging() {
    fs.mkdirSync(logsDir, { recursive: true });
    const logFile = path.join(logsDir, 'main.log');

    // Keep the log from growing without bound across launches.
    try {
        if (fs.existsSync(logFile) && fs.statSync(logFile).size > 5 * 1024 * 1024) {
            fs.renameSync(logFile, path.join(logsDir, 'main.previous.log'));
        }
    } catch { /* non-fatal */ }

    logStream = fs.createWriteStream(logFile, { flags: 'a' });
    log(`===== ${APP_NAME} starting (packaged=${isPackaged}, pid=${process.pid}) =====`);
    log(`rootPath=${rootPath}`);
    log(`version=${beamlink.version}${beamlink.isNew ? ' (first start of this update)' : ''}`);
    log(`dataDir=${dataDir}`);
}

function log(...parts) {
    const line = `[${new Date().toISOString()}] ${parts.join(' ')}`;
    console.log(line);
    if (logStream) logStream.write(line + '\n');
}

// Pipe a child process's output into the main log with a prefix.
function pipeToLog(child, prefix) {
    const emit = (buf) => {
        const text = buf.toString().replace(/\s+$/, '');
        if (text) log(`${prefix}: ${text}`);
    };
    if (child.stdout) child.stdout.on('data', emit);
    if (child.stderr) child.stderr.on('data', emit);
}

/* ------------------------------------------------------------------ *
 * Small helpers
 * ------------------------------------------------------------------ */

// Run a command to completion, resolving with its exit code and output.
function run(cmd, args, opts = {}) {
    return new Promise((resolve) => {
        log(`exec: ${cmd} ${args.join(' ')}`);
        const child = spawn(cmd, args, opts);
        let output = '';

        const capture = (buf) => { output += buf.toString(); };
        if (child.stdout) child.stdout.on('data', capture);
        if (child.stderr) child.stderr.on('data', capture);
        pipeToLog(child, path.basename(cmd));

        child.on('error', (err) => {
            log(`exec error (${path.basename(cmd)}): ${err.message}`);
            resolve({ code: -1, output });
        });
        child.on('close', (code) => resolve({ code, output }));
    });
}

// Scan upwards from `start` for a port nothing is listening on.
function findFreePort(start, attempts = 50) {
    return new Promise((resolve, reject) => {
        let port = start;
        let tried = 0;

        const attempt = () => {
            if (tried++ >= attempts) {
                return reject(new Error(`No free port found in range ${start}-${start + attempts}`));
            }
            const server = net.createServer();
            server.once('error', () => {
                port++;
                attempt();
            });
            server.once('listening', () => server.close(() => resolve(port)));
            server.listen(port, '127.0.0.1');
        };

        attempt();
    });
}

function sendRawBytes(deviceName, payload, docName, labels) {
    if (!isWin || !deviceName) return;

    const encodedPayload = Buffer.from(payload).toString('base64');
    const safeName = deviceName.replace(/'/g, "''");
    const safeDoc = docName.replace(/'/g, "''");
    const script = `
$printerName = '${safeName}'
$payload = '${encodedPayload}'
$signature = @'
using System;
using System.Runtime.InteropServices;
public static class RawCutPrinter
{
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    public struct DOCINFO
    {
        [MarshalAs(UnmanagedType.LPWStr)] public string pDocName;
        [MarshalAs(UnmanagedType.LPWStr)] public string pOutputFile;
        [MarshalAs(UnmanagedType.LPWStr)] public string pDataType;
    }
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern bool OpenPrinter(string pPrinterName, out IntPtr phPrinter, IntPtr pDefault);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool ClosePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern IntPtr StartDocPrinter(IntPtr hPrinter, int Level, ref DOCINFO pDocInfo);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndDocPrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool StartPagePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndPagePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool WritePrinter(IntPtr hPrinter, IntPtr pBytes, int dwCount, out int dwWritten);
}
'@
Add-Type -TypeDefinition $signature
$bytes = [Convert]::FromBase64String($payload)
$handle = [IntPtr]::Zero
if (-not [RawCutPrinter]::OpenPrinter($printerName, [ref]$handle, [IntPtr]::Zero)) { Write-Error "OpenPrinter failed for $printerName"; exit 1 }
try {
    $doc = New-Object -TypeName 'RawCutPrinter+DOCINFO'
    $doc.pDocName = '${safeDoc}'
    $doc.pOutputFile = $null
    $doc.pDataType = 'RAW'
    $docHandle = [RawCutPrinter]::StartDocPrinter($handle, 1, [ref]$doc)
    if ($docHandle -eq [IntPtr]::Zero) { Write-Error "StartDocPrinter failed for $printerName"; exit 2 }
    [void][RawCutPrinter]::StartPagePrinter($handle)
    $buffer = [Runtime.InteropServices.Marshal]::AllocHGlobal($bytes.Length)
    try {
        [Runtime.InteropServices.Marshal]::Copy($bytes, 0, $buffer, $bytes.Length)
        $written = 0
        [void][RawCutPrinter]::WritePrinter($handle, $buffer, $bytes.Length, [ref]$written)
    } finally {
        [Runtime.InteropServices.Marshal]::FreeHGlobal($buffer)
    }
    [void][RawCutPrinter]::EndPagePrinter($handle)
    [void][RawCutPrinter]::EndDocPrinter($handle)
} finally {
    [void][RawCutPrinter]::ClosePrinter($handle)
}
`;
    const encoded = Buffer.from(script, 'utf16le').toString('base64');
    const child = spawn('powershell.exe', ['-NoProfile', '-NonInteractive', '-EncodedCommand', encoded], { windowsHide: true });
    let output = '';
    if (child.stdout) child.stdout.on('data', (buf) => { output += buf.toString(); });
    if (child.stderr) child.stderr.on('data', (buf) => { output += buf.toString(); });
    child.on('error', (err) => log(`${labels.join('/')} error for ${deviceName}: ${err.message}`));
    child.on('close', (code) => {
        const detail = output.trim();
        const suffix = code === 0 ? '' : ` (exit ${code}${detail ? `: ${detail}` : ''})`;
        labels.forEach(label => log(`${label} ${code === 0 ? 'sent' : 'failed'} to ${deviceName}${suffix}`));
    });
}

function sendRawCut(deviceName) {
    sendRawBytes(deviceName, Buffer.from([0x0a, 0x0a, 0x0a, 0x1d, 0x56, 0x42, 0x00]), 'Receipt cut', ['Raw cut']);
}

function sendRawReceiptExtras(deviceName, qrMatrix, autoCut) {
    const scale = 6;
    const modules = qrMatrix[0].length;
    const widthDots = modules * scale;
    const bytesPerRow = Math.ceil(widthDots / 8);
    const rows = qrMatrix.map(row => {
        const scaled = row.split('').map(bit => bit.repeat(scale)).join('');
        const bytes = Buffer.alloc(bytesPerRow);
        for (let x = 0; x < widthDots; x++) {
            if (scaled[x] === '1') bytes[x >> 3] |= 0x80 >> (x & 7);
        }
        return bytes;
    });

    const parts = [
        Buffer.from([0x1b, 0x40, 0x1b, 0x61, 0x01, 0x0a, 0x0a]),
        Buffer.from([
            0x1d, 0x76, 0x30, 0x00,
            bytesPerRow & 0xff, (bytesPerRow >> 8) & 0xff,
            rows.length & 0xff, (rows.length >> 8) & 0xff,
        ]),
        ...rows,
        Buffer.from([0x0a, 0x0a]),
    ];
    const labels = ['Raw QR'];
    if (autoCut) {
        parts.push(Buffer.from([0x1d, 0x56, 0x42, 0x00]));
        labels.push('Raw cut');
    }

    sendRawBytes(deviceName, Buffer.concat(parts), 'Receipt QR', labels);
}

/* ------------------------------------------------------------------ *
 * Desktop integration
 * ------------------------------------------------------------------ */

function readSettings() {
    try {
        return JSON.parse(fs.readFileSync(settingsPath, 'utf-8'));
    } catch {
        return {};
    }
}

function writeSettings(settings) {
    try {
        fs.writeFileSync(settingsPath, JSON.stringify(settings, null, 2), 'utf-8');
    } catch (err) {
        log(`Could not persist settings: ${err.message}`);
    }
}

const VALID_PRINTER_ROLES = new Set(['receipt_printer', 'invoice_printer', 'takings_printer']);

const VIRTUAL_PRINTER_PATTERN = /(anydesk|onenote|print to pdf|xps|fax|send to)/i;
const RECEIPT_PRINTER_PATTERN = /(receipt|thermal|epson|star|bixolon|xprinter|rongta|zywell|gprinter|hoin|snbc|pos[- _]?[58])/i;
const PRINTER_STATE_CACHE_MS = 10000;
const BLOCKING_PRINTER_ERRORS = new Set([4, 6, 7, 8, 9, 10, 11, 12, 13]);

let printerStateCache = { at: 0, states: null };

function printerText(printer) {
    return `${printer.displayName || ''} ${printer.name || ''}`.trim();
}

function isVirtualPrinter(printer) {
    return VIRTUAL_PRINTER_PATTERN.test(printerText(printer));
}

function isReceiptPrinter(printer) {
    return RECEIPT_PRINTER_PATTERN.test(printerText(printer));
}

function windowsPrinterIsReady(state) {
    if (!state) return true;
    if (state.WorkOffline === true || state.WorkOffline === 1 || String(state.WorkOffline).toLowerCase() === 'true') {
        return false;
    }

    const status = Number(state.PrinterStatus);
    const error = Number(state.DetectedErrorState);

    // Only block if explicitly offline or stopped printing
    if (status === 7 || error === 9) return false;
    if (status === 6) return false;
    if (BLOCKING_PRINTER_ERRORS.has(error)) return false;

    // Notice: Do NOT mark unavailable for status 1 ("Other"), 2 ("Unknown"), or error 0/1.
    // Thermal receipt printers on Windows (POS-58, POS-80, Xprinter, etc.) typically report
    // status 1 or 2 because their generic USB drivers lack full bidirectional status polling.
    return true;
}

function queryWindowsPrinterStates() {
    if (!isWin) return Promise.resolve(null);

    if (printerStateCache.states && Date.now() - printerStateCache.at < PRINTER_STATE_CACHE_MS) {
        return Promise.resolve(printerStateCache.states);
    }

    const script = 'Get-CimInstance Win32_Printer | Select-Object Name,Default,WorkOffline,PrinterStatus,DetectedErrorState | ConvertTo-Json -Compress';

    return new Promise((resolve) => {
        const child = spawn('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', script], { windowsHide: true });
        let stdout = '';

        child.stdout.on('data', (buf) => { stdout += buf.toString(); });
        child.on('error', () => resolve(printerStateCache.states));
        child.on('close', () => {
            let parsed;
            try {
                parsed = JSON.parse(stdout.trim() || '[]');
            } catch {
                return resolve(printerStateCache.states);
            }

            const rows = Array.isArray(parsed) ? parsed : [parsed];
            const states = new Map();
            for (const row of rows) {
                if (row && row.Name) states.set(String(row.Name).toLowerCase(), row);
            }

            printerStateCache = { at: Date.now(), states };
            resolve(states);
        });
    });
}

async function resolvePrinter(event, printerRole, preferredName = '') {
    const role = VALID_PRINTER_ROLES.has(printerRole) ? printerRole : 'receipt_printer';
    const settings = readSettings();
    const configured = preferredName || (settings.printers || {})[role] || '';

    let printers = [];
    try {
        printers = await event.sender.getPrintersAsync();
    } catch (err) {
        log(`getPrintersAsync failed: ${err.message}`);
    }

    const states = await queryWindowsPrinterStates();
    let defaultName = '';
    if (states) {
        for (const [name, state] of states) {
            if (state && state.Default) defaultName = name;
        }
    }
    if (!defaultName) {
        const sysDef = printers.find((p) => p.isDefault);
        if (sysDef) defaultName = sysDef.name.toLowerCase();
    }

    const candidates = printers.map((printer) => ({
        name: printer.name,
        displayName: printer.displayName || printer.name,
        available: states ? windowsPrinterIsReady(states.get(String(printer.name).toLowerCase())) : true,
        virtual: isVirtualPrinter(printer),
        isDefault: String(printer.name).toLowerCase() === defaultName,
        configured: configured !== '' && String(printer.name).toLowerCase() === configured.toLowerCase(),
    }));

    // If a configured printer matches an installed device, ALWAYS use it!
    const configuredCandidate = candidates.find((printer) => printer.configured);
    if (configuredCandidate) {
        if (!settings.printers || settings.printers[role] !== configuredCandidate.name) {
            settings.printers = settings.printers || {};
            settings.printers[role] = configuredCandidate.name;
            writeSettings(settings);
        }
        return {
            ...configuredCandidate,
            available: true,
            source: 'configured',
            configured: configuredCandidate.name,
        };
    }

    // Otherwise, find a connected non-virtual receipt printer or default
    const nonVirtual = candidates.filter((printer) => !printer.virtual);
    const detected = nonVirtual.find((printer) => printer.available && isReceiptPrinter(printer))
        || nonVirtual.find((printer) => isReceiptPrinter(printer))
        || nonVirtual.find((printer) => printer.available && printer.isDefault)
        || nonVirtual.find((printer) => printer.isDefault)
        || nonVirtual.find((printer) => printer.available)
        || nonVirtual[0]
        || candidates[0];

    if (detected) {
        if (!configured) {
            settings.printers = settings.printers || {};
            settings.printers[role] = detected.name;
            writeSettings(settings);
        }

        return {
            ...detected,
            available: true,
            source: 'detected',
            configured,
            configuredAvailable: Boolean(configuredCandidate),
        };
    }

    return {
        name: configured,
        displayName: configured,
        available: false,
        virtual: false,
        isDefault: false,
        configured,
        configuredAvailable: false,
        source: 'none',
    };
}

// Native printing — bypasses the OS print dialog and sends straight to the
// configured physical printer, falling back to whichever connected printer
// the OS reports when the configured one is missing.
ipcMain.handle('print-silently', async (event, printerRole, preferredName, autoCut, qrMatrix) => {
    const resolved = await resolvePrinter(event, printerRole, preferredName);

    if (!resolved.name) {
        return {
            success: false,
            error: 'No receipt printer was detected. Check that the printer is powered on and connected, then try again.',
            printer: null,
        };
    }

    return new Promise((resolve) => {
        event.sender.print(
            { silent: true, printBackground: true, deviceName: resolved.name, margins: { marginType: 'none' } },
            (success, failureReason) => {
                log(`Print ${success ? 'succeeded' : 'failed'} on ${resolved.name}${success ? '' : `: ${failureReason || 'unknown error'}`}`);
                if (success && printerRole === 'receipt_printer') {
                    if (Array.isArray(qrMatrix) && qrMatrix.length) {
                        sendRawReceiptExtras(resolved.name, qrMatrix, autoCut);
                    } else if (autoCut) {
                        sendRawCut(resolved.name);
                    }
                }
                resolve({
                    success,
                    error: success ? null : (failureReason || 'The printer did not accept the receipt.'),
                    printer: resolved.name,
                    source: resolved.source,
                });
            },
        );
    });
});

ipcMain.handle('list-printers', async (event) => {
    try {
        const printers = await event.sender.getPrintersAsync();
        const states = await queryWindowsPrinterStates();

        return printers.map((printer) => ({
            ...printer,
            available: states ? windowsPrinterIsReady(states.get(String(printer.name).toLowerCase())) : true,
            virtual: isVirtualPrinter(printer),
        }));
    } catch (err) {
        log(`getPrintersAsync failed: ${err.message}`);
        return [];
    }
});

ipcMain.handle('resolve-printer', (event, printerRole) => resolvePrinter(event, printerRole));

ipcMain.handle('get-selected-printer', (event, printerRole) => {
    const role = VALID_PRINTER_ROLES.has(printerRole) ? printerRole : 'receipt_printer';
    return (readSettings().printers || {})[role] || '';
});

ipcMain.handle('set-selected-printer', (event, printerRole, deviceName) => {
    const role = VALID_PRINTER_ROLES.has(printerRole) ? printerRole : 'receipt_printer';
    const settings = readSettings();
    settings.printers = settings.printers || {};
    settings.printers[role] = deviceName || '';
    writeSettings(settings);

    return true;
});

// Sends the user to the OS Bluetooth pairing screen. A Bluetooth receipt
// printer is paired at the OS level (Windows Settings > Bluetooth & devices),
// after which it appears in listPrinters() and can be selected like any
// USB/cable printer.
ipcMain.handle('open-bluetooth-settings', () => {
    if (process.platform === 'win32') {
        shell.openExternal('ms-settings:bluetooth').catch(() => {});
        return true;
    }
    if (process.platform === 'darwin') {
        shell.openExternal('x-apple.systempreferences:com.apple.BluetoothSettings').catch(() => {});
        return true;
    }

    // Linux desktops vary too much to guess a settings URL; the user can
    // pair from their desktop's Bluetooth panel and then click Detect.
    return false;
});

// A till is expected to come back up on its own after a power cut or reboot,
// so launch-at-login defaults to on. Users can turn it off from the menu.
function applyAutoLaunch(enabled) {
    if (!isPackaged) return; // dev runs would register the electron.exe stub
    try {
        app.setLoginItemSettings({ openAtLogin: enabled, path: process.execPath, args: [] });
        log(`Launch at login: ${enabled ? 'enabled' : 'disabled'}`);
    } catch (err) {
        log(`Could not set login item: ${err.message}`);
    }
}

function initAutoLaunch() {
    const settings = readSettings();
    if (settings.openAtLogin === undefined) {
        settings.openAtLogin = true;
        writeSettings(settings);
    }
    applyAutoLaunch(settings.openAtLogin);
    return settings.openAtLogin;
}

async function printTestReceipt() {
    if (!PORT) {
        log('Test receipt requested before the local server was ready');
        return;
    }

    log('Printing test receipt');
    const win = new BrowserWindow({
        width: 1,
        height: 1,
        show: false,
        webPreferences: { nodeIntegration: false, contextIsolation: true, preload: preloadPath },
    });

    try {
        await win.loadURL(`http://127.0.0.1:${PORT}/sales/testReceipt`);

        const configured = (readSettings().printers || {}).receipt_printer || '';
        let deviceName = configured;

        if (!deviceName) {
            const printers = await win.webContents.getPrintersAsync();
            const printerText = (printer) => `${printer.displayName || ''} ${printer.name || ''}`;
            const match = printers.find((printer) =>
                RECEIPT_PRINTER_PATTERN.test(printerText(printer))
                && !VIRTUAL_PRINTER_PATTERN.test(printerText(printer)))
                || printers.find((printer) => printer.isDefault);
            deviceName = match ? match.name : '';
        }

        if (!deviceName) {
            throw new Error('No receipt printer configured');
        }

        const qrMatrix = await win.webContents.executeJavaScript('window.receiptQrMatrix || []');

        win.webContents.print(
            { silent: true, printBackground: true, deviceName, margins: { marginType: 'none' } },
            (success, failureReason) => {
                log(`Test receipt print ${success ? 'succeeded' : 'failed'} on ${deviceName}${success ? '' : `: ${failureReason || 'unknown error'}`}`);
                if (success) {
                    if (Array.isArray(qrMatrix) && qrMatrix.length) {
                        sendRawReceiptExtras(deviceName, qrMatrix, true);
                    } else {
                        sendRawCut(deviceName);
                    }
                }
                if (!win.isDestroyed()) win.close();
            },
        );

        setTimeout(() => {
            if (!win.isDestroyed()) win.close();
        }, 10000);
    } catch (err) {
        log(`Test receipt failed: ${err.message}`);
        if (!win.isDestroyed()) win.close();
    }
}

function buildMenu() {
    const settings = readSettings();

    const template = [
        {
            label: '&File',
            submenu: [
                {
                    label: 'Start automatically when I sign in',
                    type: 'checkbox',
                    checked: settings.openAtLogin !== false,
                    enabled: isPackaged,
                    click: (item) => {
                        const current = readSettings();
                        current.openAtLogin = item.checked;
                        writeSettings(current);
                        applyAutoLaunch(item.checked);
                    },
                },
                { type: 'separator' },
                {
                    label: '&Print Test Receipt',
                    accelerator: 'CmdOrCtrl+Alt+T',
                    click: () => printTestReceipt(),
                },
                {
                    label: 'Open logs folder',
                    click: () => shell.openPath(logsDir),
                },
                {
                    label: updateReady ? 'Restart to use the new update' : 'Up to date with the server',
                    enabled: updateReady,
                    click: () => restartApp(),
                },
                { type: 'separator' },
                { role: 'quit', label: 'Exit' },
            ],
        },
        {
            label: '&View',
            submenu: [
                { role: 'reload' },
                { role: 'forceReload' },
                { type: 'separator' },
                { role: 'resetZoom' },
                { role: 'zoomIn' },
                { role: 'zoomOut' },
                { type: 'separator' },
                { role: 'togglefullscreen' },
                { role: 'toggleDevTools' },
            ],
        },
        {
            label: '&Edit',
            submenu: [
                { role: 'undo' }, { role: 'redo' }, { type: 'separator' },
                { role: 'cut' }, { role: 'copy' }, { role: 'paste' }, { role: 'selectAll' },
            ],
        },
    ];

    Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

function setSplashStatus(text) {
    log(`status: ${text}`);
    if (splashWindow && !splashWindow.isDestroyed()) {
        splashWindow.webContents
            .executeJavaScript(`window.setStatus(${JSON.stringify(text)})`)
            .catch(() => { /* splash may be closing */ });
    }
}

/* ------------------------------------------------------------------ *
 * Filesystem / configuration setup
 * ------------------------------------------------------------------ */

function ensureDirectories() {
    const dirs = [
        dataDir, dbDir, logsDir,
        path.join(dataDir, 'sessions'),
        path.join(dataDir, 'writable'),
        path.join(dataDir, 'writable', 'cache'),
        path.join(dataDir, 'writable', 'logs'),
        path.join(dataDir, 'writable', 'session'),
        path.join(dataDir, 'writable', 'uploads'),
        path.join(dataDir, 'writable', 'backup'),
        path.join(dataDir, 'writable', 'debugbar'),
        path.join(publicDataDir, 'uploads', 'item_pics'),
        path.join(publicDataDir, 'uploads', 'print_jobs'),
    ];
    dirs.forEach((dir) => {
        if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
    });

    // Installs from before updates kept uploads inside the program folder.
    const oldUploads = path.join(beamlink.installedDir, 'public', 'uploads');
    if (isPackaged && fs.existsSync(oldUploads)) {
        fs.cpSync(oldUploads, path.join(publicDataDir, 'uploads'), { recursive: true, force: false });
    }

    // Copy .env.example as .env if not present (required for CodeIgniter to boot)
    if (!fs.existsSync(envPath)) {
        const envSource = path.join(beamlink.installedDir, '.env.example');
        if (!fs.existsSync(envSource)) {
            throw new Error(`Missing .env.example at ${envSource}`);
        }
        fs.copyFileSync(envSource, envPath);
        log('Created .env from .env.example');
    }
}

// Does this .env line assign `key`? Returns the comment state so an active
// assignment can be preferred over a commented-out example of the same key.
function classifyEnvLine(line, key) {
    const trimmed = line.trim();
    const commented = trimmed.startsWith('#');
    const body = commented ? trimmed.replace(/^#+\s*/, '') : trimmed;

    if (!body.toLowerCase().startsWith(key.toLowerCase())) return null;
    // Must be `key =`, not a longer key that merely starts the same way.
    if (!/^\s*=/.test(body.slice(key.length))) return null;

    return { commented };
}

function setEnvKey(lines, key, value) {
    const assignment = `${key} = ${value}`;

    let commentedAt = -1;
    for (let i = 0; i < lines.length; i++) {
        const match = classifyEnvLine(lines[i], key);
        if (!match) continue;
        if (!match.commented) {
            lines[i] = assignment;
            return;
        }
        if (commentedAt === -1) commentedAt = i;
    }

    // No active assignment: uncomment the first example, else append.
    if (commentedAt !== -1) lines[commentedAt] = assignment;
    else lines.push(assignment);
}

// Ports are chosen at runtime, so the .env has to be re-pointed on every
// launch or CodeIgniter will dial the previous run's database port.
function syncEnvPorts() {
    const raw = fs.readFileSync(envPath, 'utf-8');
    const eol = raw.includes('\r\n') ? '\r\n' : '\n';
    const lines = raw.split(/\r?\n/);

    for (const group of ['default', 'development', 'tests']) {
        setEnvKey(lines, `database.${group}.port`, DB_PORT);
    }
    // Only consulted from the CLI (migrations); HTTP requests derive it from the Host header.
    setEnvKey(lines, 'app.baseURL', `'http://127.0.0.1:${PORT}/'`);

    fs.writeFileSync(envPath, lines.join(eol), 'utf-8');
    log(`.env synced (http=${PORT}, db=${DB_PORT})`);
}

function writeMyIni() {
    const fwd = (p) => p.replace(/\\/g, '/');
    let content = `[mysqld]\nport=${DB_PORT}\n`;

    if (isWin) {
        content += `basedir="${fwd(mariadbDir)}"\n`;
        content += `datadir="${fwd(dbDir)}"\n`;
        content += `plugin_dir="${fwd(mariadbDir)}/lib/plugin"\n`;
        content += `\n[client]\nport=${DB_PORT}\nplugin_dir="${fwd(mariadbDir)}/lib/plugin"\n`;
    } else {
        content += `datadir="${fwd(dbDir)}"\nsocket="${fwd(dataDir)}/mysql.sock"\n`;
        content += `\n[client]\nport=${DB_PORT}\nsocket="${fwd(dataDir)}/mysql.sock"\n`;
    }

    fs.writeFileSync(myIniPath, content);
}

/* ------------------------------------------------------------------ *
 * Database lifecycle
 * ------------------------------------------------------------------ */

async function initDatabaseIfNeeded() {
    if (fs.existsSync(path.join(dbDir, 'mysql'))) return;

    setSplashStatus('Preparing the database for first use\u2026');

    const initCmd = path.join(mariadbDir, 'bin', isWin ? 'mysql_install_db.exe' : 'mysql_install_db');
    const initArgs = isWin
        ? [`--datadir=${dbDir}`, '--password=', `--port=${DB_PORT}`]
        : [`--datadir=${dbDir}`, `--basedir=${mariadbDir}`];

    const { code } = await run(initCmd, initArgs);
    if (code !== 0) {
        throw new Error(`Failed to initialize the database (exit code ${code}).`);
    }
}

async function startDatabaseServer() {
    setSplashStatus('Starting the database\u2026');

    dbProcess = spawn(mariadbdPath, [`--defaults-file=${myIniPath}`]);
    pipeToLog(dbProcess, 'mariadb');

    dbProcess.on('exit', (code) => {
        log(`mariadbd exited with code ${code}`);
        dbProcess = null;
    });

    // mariadb-admin ping returns 0 once the server accepts connections.
    const maxAttempts = 60;
    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        if (!dbProcess) throw new Error('The database server stopped unexpectedly during startup.');

        const { code } = await run(mariadbAdminPath, [
            `--defaults-file=${myIniPath}`,
            '-u', 'root', '-P', String(DB_PORT), '-h', '127.0.0.1',
            'ping',
        ]);
        if (code === 0) {
            log(`MariaDB ready after ${attempt} attempt(s)`);
            return;
        }
        await new Promise((r) => setTimeout(r, 1000));
    }

    throw new Error(`The database did not become ready within ${maxAttempts} seconds.`);
}

async function provisionDatabase() {
    setSplashStatus('Configuring the database\u2026');

    const sql = [
        'CREATE DATABASE IF NOT EXISTS ospos CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;',
        "CREATE USER IF NOT EXISTS 'admin'@'127.0.0.1' IDENTIFIED BY 'pointofsale';",
        "CREATE USER IF NOT EXISTS 'admin'@'localhost' IDENTIFIED BY 'pointofsale';",
        "GRANT ALL PRIVILEGES ON ospos.* TO 'admin'@'127.0.0.1';",
        "GRANT ALL PRIVILEGES ON ospos.* TO 'admin'@'localhost';",
        'FLUSH PRIVILEGES;',
    ].join(' ');

    const { code } = await run(mariadbPath, [
        `--defaults-file=${myIniPath}`,
        '-u', 'root', '-P', String(DB_PORT), '-h', '127.0.0.1',
        '-e', sql,
    ]);

    if (code !== 0) {
        throw new Error(`Failed to create the application database (exit code ${code}).`);
    }
}

// A new version may change the tables, so keep the database as it was.
async function backUpBeforeUpdate() {
    setSplashStatus('Backing up before the update\u2026');
    const folder = path.join(dataDir, 'writable', 'backup');
    const file = path.join(folder, `before-update-${beamlink.version}.sql`);
    const { code } = await run(path.join(mariadbDir, 'bin', exe('mariadb-dump')), [
        `--defaults-file=${myIniPath}`,
        '-u', 'root', '-P', String(DB_PORT), '-h', '127.0.0.1',
        '--single-transaction', '--routines', '--triggers', `--result-file=${file}`, 'ospos',
    ]);
    if (code !== 0) throw new Error('The database could not be backed up before the update.');
    const old = fs.readdirSync(folder).filter((name) => /^before-update-\d+\.sql$/.test(name)).sort().slice(0, -3);
    old.forEach((name) => fs.rmSync(path.join(folder, name), { force: true }));
}

/* ------------------------------------------------------------------ *
 * Updates from the server
 * ------------------------------------------------------------------ */

async function download(url) {
    const response = await web.fetch(url, { signal: AbortSignal.timeout(120000), cache: 'no-store' });
    if (!response.ok) throw new Error(`${url} answered ${response.status}`);
    return Buffer.from(await response.arrayBuffer());
}

// Fetched quietly while people work and used from the next start. A till that
// is left on overnight restarts by itself once nobody has touched it for an hour.
function startUpdates() {
    if (!isPackaged) return;
    const publicKey = fs.readFileSync(path.join(beamlink.installedDir, 'electron', 'update-key.pem'), 'utf-8');
    let busy = false;
    const check = async () => {
        if (busy || isQuitting) return;
        busy = true;
        try {
            const version = await beamlink.releases.fetchUpdate({ server: SERVER_ADDRESS, publicKey, dataDir, installedDir: beamlink.installedDir, runningRoot: rootPath, get: download, log });
            if (version) {
                updateReady = true;
                buildMenu();
                new Notification({ title: APP_NAME, body: 'An update is ready. It is used the next time the app starts.' }).show();
            }
        } catch (err) {
            log(`Update check: ${err.message}`);
        } finally {
            busy = false;
        }
        const hour = new Date().getHours();
        if (updateReady && (hour >= 21 || hour < 5) && powerMonitor.getSystemIdleTime() > NIGHT_IDLE_SECONDS) restartApp();
    };
    setTimeout(check, UPDATE_FIRST_CHECK_MS);
    updateTimer = setInterval(check, UPDATE_CHECK_MS);
}

function restartApp() {
    log('Restarting');
    app.relaunch();
    app.quit();
}

// Before the first PHP command: without its extensions PHP cannot run the app.
function preparePhp() {
    const bundledPhpIni = path.join(phpDir, 'php.ini');
    const extDir = path.join(phpDir, 'ext').replace(/\\/g, '/');
    const caCertPath = path.join(phpDir, 'extras', 'ssl', 'cacert.pem').replace(/\\/g, '/');

    // The bundled php.ini ships without absolute paths for a few settings
    // that require them; rewrite them so PHP works regardless of install
    // location. Handles both a bare directive and its commented-out form
    // (e.g. ";curl.cainfo =") since the shipped ini has the latter.
    if (fs.existsSync(bundledPhpIni)) {
        try {
            let ini = fs.readFileSync(bundledPhpIni, 'utf-8');
            const original = ini;

            const setDirective = (name, value) => {
                const re = new RegExp(`^;?\\s*${name}\\s*=.*$`, 'gm');
                const line = `${name} = "${value}"`;
                ini = re.test(ini) ? ini.replace(re, line) : `${ini}\n${line}\n`;
            };

            setDirective('extension_dir', extDir);
            // PHP allows 2 MB by default, which most design photos exceed.
            setDirective('upload_max_filesize', '32M');
            setDirective('post_max_size', '40M');
            // Without an explicit CA bundle, cURL/OpenSSL in this bundled,
            // non-system-installed PHP can't verify any HTTPS certificate
            // chain at all — every outbound call (EcoCash, ZIMRA, Pesepay,
            // WhatsApp, etc.) fails with "unable to get local issuer
            // certificate". Point both at curl's maintained Mozilla bundle.
            if (fs.existsSync(caCertPath)) {
                setDirective('curl.cainfo', caCertPath);
                setDirective('openssl.cafile', caCertPath);
            } else {
                log(`CA bundle not found at ${caCertPath}; HTTPS calls may fail SSL verification`);
            }

            if (ini !== original) fs.writeFileSync(bundledPhpIni, ini, 'utf-8');
        } catch (err) {
            // Read-only install dir is fine as long as a previous run fixed it.
            log(`Could not rewrite php.ini: ${err.message}`);
        }
    }
}

async function runMigrations() {
    if (!fs.existsSync(sparkScript)) {
        log(`spark script not found at ${sparkScript}, skipping migrations`);
        return;
    }

    setSplashStatus('Updating the database schema\u2026');

    const { code, output } = await run(phpBinary, [sparkScript, 'migrate', '--all'], {
        cwd: rootPath,
        env: { ...process.env, OSPOS_DATA_DIR: dataDir, PHPRC: phpDir },
    });

    // spark exits 0 even when a migration throws, so the output has to be
    // inspected too. A half-built schema is worse than a clear failure.
    const failure = /\[(?:\w+\\)*\w*Exception\]|Unable to connect to the database|PHP Fatal error/i.exec(output);

    if (code !== 0 || failure) {
        const detail = failure ? failure[0] : `exit code ${code}`;
        throw new Error(`Database migration failed (${detail}). See the log for details.`);
    }
}

// Ask MariaDB to close cleanly. A hard kill on a POS database risks losing
// or corrupting the most recent transactions.
function shutdownDatabase() {
    return new Promise((resolve) => {
        if (!dbProcess) return resolve();

        log('Requesting graceful MariaDB shutdown');
        const child = spawn(mariadbAdminPath, [
            `--defaults-file=${myIniPath}`,
            '-u', 'root', '-P', String(DB_PORT), '-h', '127.0.0.1',
            'shutdown',
        ]);
        pipeToLog(child, 'mariadb-admin');

        let settled = false;
        const finish = (how) => {
            if (settled) return;
            settled = true;
            log(`MariaDB shutdown: ${how}`);
            if (dbProcess && dbProcess.pid) treeKill(dbProcess.pid, 'SIGKILL', () => resolve());
            else resolve();
        };

        if (dbProcess) dbProcess.once('exit', () => finish('clean exit'));
        child.on('error', () => finish('admin command failed'));
        // Don't let a wedged database block quitting forever.
        setTimeout(() => finish('timed out'), 10000);
    });
}

/* ------------------------------------------------------------------ *
 * PHP application server
 * ------------------------------------------------------------------ */

function startPHP() {
    setSplashStatus('Starting the application\u2026');

    // PHP's built-in server with rewrite.php mimics the Apache/nginx routing.
    phpProcess = spawn(phpBinary, [
        '-S', `127.0.0.1:${PORT}`,
        '-t', publicDir,
        rewriteScript,
    ], {
        cwd: publicDir,
        env: { ...process.env, OSPOS_DATA_DIR: dataDir, PHPRC: phpDir },
    });

    pipeToLog(phpProcess, 'php');

    phpProcess.on('exit', (code) => {
        log(`php exited with code ${code}`);
        const wasRunning = phpProcess !== null;
        phpProcess = null;
        if (!isQuitting && !startupFailed && wasRunning) {
            fail(new Error(`The application server stopped unexpectedly (exit code ${code}).`));
        }
    });
}

/* ------------------------------------------------------------------ *
 * Windows
 * ------------------------------------------------------------------ */

function createSplash() {
    splashWindow = new BrowserWindow({
        width: 420,
        height: 320,
        frame: false,
        resizable: false,
        center: true,
        show: true,
        backgroundColor: '#2c3e50',
        webPreferences: { nodeIntegration: false, contextIsolation: true },
    });
    splashWindow.loadFile(path.join(__dirname, 'splash.html'));
    splashWindow.on('closed', () => { splashWindow = null; });
}

function createMainWindow() {
    mainWindow = new BrowserWindow({
        width: 1280,
        height: 800,
        show: false,
        autoHideMenuBar: true,
        title: APP_NAME,
        backgroundColor: '#ffffff',
        // New-job alerts must ring before anybody has clicked in the window.
        webPreferences: { nodeIntegration: false, contextIsolation: true, preload: preloadPath, autoplayPolicy: 'no-user-gesture-required' },
    });

    mainWindow.maximize();

    // Keep the app itself on localhost; send anything else to the real browser.
    const isLocal = (url) => {
        try {
            const u = new URL(url);
            return u.hostname === '127.0.0.1' && u.port === String(PORT);
        } catch {
            return false;
        }
    };

    mainWindow.webContents.setWindowOpenHandler(({ url }) => {
        if (!isLocal(url)) {
            shell.openExternal(url);
            return { action: 'deny' };
        }
        // A target="_blank" link (e.g. "Print Last Receipt") opens as a new
        // child BrowserWindow with its own fresh webPreferences — without
        // repeating the preload here, window.beamlinkPrint would simply be
        // undefined on that window and it'd silently fall back to the OS
        // print dialog instead of printing straight to the receipt printer.
        return {
            action: 'allow',
            overrideBrowserWindowOptions: {
                webPreferences: { nodeIntegration: false, contextIsolation: true, preload: preloadPath },
            },
        };
    });

    mainWindow.webContents.on('will-navigate', (event, url) => {
        if (!isLocal(url)) {
            event.preventDefault();
            shell.openExternal(url);
        }
    });

    mainWindow.on('closed', () => { mainWindow = null; });

    return mainWindow.loadURL(`http://127.0.0.1:${PORT}`).then(() => {
        mainWindow.show();
        if (splashWindow && !splashWindow.isDestroyed()) splashWindow.close();
    });
}

/* ------------------------------------------------------------------ *
 * Startup / shutdown
 * ------------------------------------------------------------------ */

function fail(err) {
    if (startupFailed) return;
    startupFailed = true;

    const message = err && err.message ? err.message : String(err);
    log(`STARTUP ERROR: ${message}`);
    if (err && err.stack) log(err.stack);

    // An update that does not start is dropped, and the version before it runs.
    if (beamlink.fallBack()) {
        log('Going back to the version before this update');
        restartApp();
        return;
    }

    if (splashWindow && !splashWindow.isDestroyed()) {
        splashWindow.webContents
            .executeJavaScript(`window.setError(${JSON.stringify(message)})`)
            .catch(() => {});
    }

    dialog.showErrorBox(
        `${APP_NAME} could not start`,
        `${message}\n\nA detailed log is available at:\n${path.join(logsDir, 'main.log')}`,
    );

    app.quit();
}

async function startup() {
    ensureDirectories();
    initAutoLaunch();
    buildMenu();

    PORT = await findFreePort(HTTP_PORT_START);
    DB_PORT = await findFreePort(DB_PORT_START);
    log(`Using http port ${PORT}, database port ${DB_PORT}`);

    syncEnvPorts();
    writeMyIni();

    preparePhp();

    await initDatabaseIfNeeded();
    await startDatabaseServer();
    await provisionDatabase();
    if (beamlink.isNew) await backUpBeforeUpdate();
    await runMigrations();

    startPHP();

    setSplashStatus('Almost ready\u2026');
    // CodeIgniter's routes are GET-only and 404 on HEAD, so force wait-on
    // past its default HEAD probe or it times out against a healthy server.
    await waitOn({ resources: [`http-get://127.0.0.1:${PORT}`], timeout: 60000, interval: 250 });

    await createMainWindow();
    startPrintJobAutoSync();
    startSyncWorker();
    beamlink.confirm();
    startUpdates();
    log('Startup complete');
}

// Pulls new/updated print jobs from the BeamLink ERP on a timer so they
// show up on the Kanban board without anyone needing to click "Sync".
// Runs for as long as the app is open, independent of which page (if any)
// is on screen.
function startPrintJobAutoSync() {
    const poll = () => {
        if (!phpProcess) return; // server not up (or shutting down) \u2014 skip this tick
        const req = http.get(
            { host: '127.0.0.1', port: PORT, path: '/webhook/beamlink/pull-jobs', timeout: 15000 },
            (res) => {
                let body = '';
                res.on('data', (chunk) => (body += chunk));
                res.on('end', () => {
                    if (res.statusCode !== 200) {
                        log(`Print job auto-sync: HTTP ${res.statusCode}`);
                        return;
                    }
                    try {
                        const result = JSON.parse(body);
                        if (result.status === 'ok' && (result.imported || result.updated)) {
                            log(`Print job auto-sync: ${result.imported} imported, ${result.updated} updated`);
                        }
                    } catch (err) {
                        log(`Print job auto-sync: bad response (${err.message})`);
                    }
                });
            },
        );
        req.on('timeout', () => req.destroy());
        req.on('error', (err) => log(`Print job auto-sync: ${err.message}`));
    };

    printJobSyncTimer = setInterval(poll, PRINT_JOB_SYNC_INTERVAL_MS);
    poll(); // don't wait a full interval for the first pull
}

// Keeps this branch and head office in step and sends queued messages, even
// when no page is open. The worker stops by itself every hour so it never
// grows old; it is started again whenever it ends.
function startSyncWorker() {
    if (isQuitting || workerProcess) return;

    const child = spawn(phpBinary, [sparkScript, 'sync:worker'], {
        cwd: rootPath,
        windowsHide: true,
        env: { ...process.env, BEAMLINK_SERVER: SERVER_ADDRESS, OSPOS_DATA_DIR: dataDir, PHPRC: phpDir },
    });
    workerProcess = child;
    pipeToLog(child, 'worker');
    child.on('error', (err) => log(`Background worker could not start: ${err.message}`));
    child.on('close', (code) => {
        workerProcess = null;
        if (isQuitting) return;
        log(`Background worker ended with code ${code}, starting it again`);
        workerTimer = setTimeout(startSyncWorker, code === 0 ? 1000 : WORKER_RESTART_MS);
    });
}

async function stopSyncWorker() {
    clearTimeout(workerTimer);
    if (!workerProcess || !workerProcess.pid) return;
    const pid = workerProcess.pid;
    workerProcess = null;
    await new Promise((resolve) => treeKill(pid, 'SIGTERM', () => resolve()));
}

async function shutdown() {
    log('Shutting down');
    clearInterval(updateTimer);
    await stopSyncWorker();
    if (printJobSyncTimer) {
        clearInterval(printJobSyncTimer);
        printJobSyncTimer = null;
    }
    if (phpProcess && phpProcess.pid) {
        const pid = phpProcess.pid;
        phpProcess = null;
        await new Promise((resolve) => treeKill(pid, 'SIGTERM', () => resolve()));
    }
    await shutdownDatabase();
    log('Shutdown complete');
    // The app exits right after this, so wait until the last lines are on disk.
    if (logStream) await new Promise((resolve) => logStream.end(resolve));
}

// boot.cjs already made sure that this is the only copy running.
app.on('second-instance', () => {
    const win = mainWindow || splashWindow;
    if (win && !win.isDestroyed()) {
        if (win.isMinimized()) win.restore();
        win.focus();
    }
});

app.whenReady().then(async () => {
    initLogging();
    createSplash();
    try {
        await startup();
    } catch (err) {
        fail(err);
    }
});

app.on('window-all-closed', () => app.quit());

app.on('before-quit', (event) => {
    if (isQuitting) return;
    isQuitting = true;
    event.preventDefault();
    shutdown()
        .catch((err) => log(`Shutdown error: ${err.message}`))
        .finally(() => app.exit(startupFailed ? 1 : 0));
});
