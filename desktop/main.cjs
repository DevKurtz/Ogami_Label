const { app, BrowserWindow, dialog, ipcMain, session } = require('electron');
const { autoUpdater } = require('electron-updater');
const { spawn } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { existsSync, mkdirSync, readFileSync, writeFileSync } = require('node:fs');
const path = require('node:path');

let server;
let window;
let portalWindow;
let localRuntime;
let updateDownloadRequested = false;
let updatesInitialized = false;

function setupAutoUpdates() {
    if (!app.isPackaged || updatesInitialized) return;
    updatesInitialized = true;

    autoUpdater.autoDownload = true;
    autoUpdater.autoInstallOnAppQuit = true;

    autoUpdater.on('update-available', () => {
        updateDownloadRequested = true;
    });

    autoUpdater.on('download-progress', (progress) => {
        if (window && !window.isDestroyed()) window.setProgressBar(progress.percent / 100);
    });

    autoUpdater.on('update-downloaded', async (info) => {
        updateDownloadRequested = false;
        if (window && !window.isDestroyed()) window.setProgressBar(-1);
        if (!window || window.isDestroyed()) {
            autoUpdater.quitAndInstall(false, true);
            return;
        }

        const result = await dialog.showMessageBox(window, {
            type: 'info',
            title: 'Update Ready to Install',
            message: `Ogami Label Studio ${info.version} is ready.`,
            detail: 'Restart now to finish installing the update, or choose Later and it will install when you close the app. Windows may ask for administrator approval.',
            buttons: ['Restart and Install', 'Later'],
            defaultId: 1,
            cancelId: 1,
            noLink: true,
        });
        if (result.response === 0) autoUpdater.quitAndInstall(false, true);
    });

    autoUpdater.on('error', async () => {
        if (!updateDownloadRequested) return;
        updateDownloadRequested = false;
        if (window && !window.isDestroyed()) {
            window.setProgressBar(-1);
            await dialog.showMessageBox(window, {
                type: 'warning',
                title: 'Update Download Failed',
                message: 'The update could not be downloaded.',
                detail: 'Check your internet connection and try again the next time you open Ogami Label Studio.',
                buttons: ['OK'],
                noLink: true,
            });
        }
    });

    const checkForUpdates = () => autoUpdater.checkForUpdates().catch(() => {});
    const initialCheck = setTimeout(checkForUpdates, 10_000);
    initialCheck.unref();
    const periodicCheck = setInterval(checkForUpdates, 6 * 60 * 60 * 1000);
    periodicCheck.unref();
}

function locations() {
    const packaged = app.isPackaged;
    const resources = process.resourcesPath;
    return {
        project: packaged ? path.join(resources, 'app') : path.resolve(__dirname, '..'),
        php: process.env.OGAMI_PHP_PATH || (packaged
            ? path.join(resources, 'php', 'php.exe')
            : path.resolve(__dirname, 'runtime', 'php', 'php.exe')),
        data: path.join(app.getPath('userData'), 'data'),
        config: path.join(app.getPath('userData'), 'desktop.json'),
    };
}

function localEnvironment(paths, port, key) {
    return {
        ...process.env,
        APP_ENV: 'local', APP_DEBUG: 'false', APP_URL: `http://127.0.0.1:${port}`,
        APP_KEY: key, LOCAL_DESKTOP: 'true',
        DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(paths.data, 'ogami.sqlite'),
        SESSION_DRIVER: 'file', CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync',
        LARAVEL_STORAGE_PATH: path.join(paths.data, 'storage'),
    };
}

function getKey(configPath) {
    let config = {};
    try { config = JSON.parse(readFileSync(configPath, 'utf8')); } catch {}
    config.appKey ||= `base64:${randomBytes(32).toString('base64')}`;
    mkdirSync(path.dirname(configPath), { recursive: true });
    writeFileSync(configPath, JSON.stringify(config, null, 2), { mode: 0o600 });
    return config.appKey;
}

function runPhp(php, args, cwd, env) {
    return new Promise((resolve, reject) => {
        const phpOptions = ['-d', `extension_dir=${path.join(path.dirname(php), 'ext')}`];
        const child = spawn(php, [...phpOptions, ...args], { cwd, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
        let output = '';
        child.stdout.on('data', chunk => { output += chunk.toString(); });
        child.stderr.on('data', chunk => { output += chunk.toString(); });
        child.once('error', reject);
        child.once('close', code => code === 0 ? resolve(output) : reject(new Error(output || `PHP exited with code ${code}.`)));
    });
}

async function startLocalApp() {
    const paths = locations();
    if (!existsSync(paths.php)) throw new Error('The desktop PHP runtime is missing. Install the complete desktop package or configure OGAMI_PHP_PATH.');
    if (!existsSync(path.join(paths.project, 'artisan')) || !existsSync(path.join(paths.project, 'vendor', 'autoload.php'))) {
        throw new Error('The local application files are incomplete. Reinstall Ogami Label Studio.');
    }
    mkdirSync(paths.data, { recursive: true });
    for (const directory of [
        'storage/app/private', 'storage/app/public', 'storage/framework/cache/data',
        'storage/framework/sessions', 'storage/framework/views', 'storage/logs',
    ]) mkdirSync(path.join(paths.data, directory), { recursive: true });

    const net = require('node:net');
    const port = await new Promise((resolve, reject) => {
        const probe = net.createServer();
        probe.once('error', reject);
        probe.listen(0, '127.0.0.1', () => {
            const { port: selectedPort } = probe.address();
            probe.close(() => resolve(selectedPort));
        });
    });
    const env = localEnvironment(paths, port, getKey(paths.config));
    localRuntime = { paths, env };
    await runPhp(paths.php, ['artisan', 'migrate', '--force', '--no-interaction'], paths.project, env);
    server = spawn(paths.php, ['-d', `extension_dir=${path.join(path.dirname(paths.php), 'ext')}`, 'artisan', 'serve', '--host=127.0.0.1', `--port=${port}`], {
        cwd: paths.project, env, windowsHide: true, stdio: 'ignore',
    });
    server.once('error', error => dialog.showErrorBox('Ogami Label Studio could not start', error.message));

    const url = `http://127.0.0.1:${port}`;
    for (let attempt = 0; attempt < 60; attempt++) {
        if (server.exitCode !== null) throw new Error('The local app stopped while starting. Restart it and try again.');
        try { const response = await fetch(`${url}/up`); if (response.ok) return url; } catch {}
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    throw new Error('Ogami Label Studio did not become ready in time.');
}

async function createWindow() {
    try {
        const url = await startLocalApp();
        window = new BrowserWindow({
            width: 1440, height: 960, minWidth: 1040, minHeight: 700,
            backgroundColor: '#f1f5f9', title: 'Ogami Label Studio',
            icon: app.isPackaged
                ? path.join(process.resourcesPath, 'ogami-icon.ico')
                : path.join(__dirname, 'assets', 'ogami-icon.ico'),
            webPreferences: { preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, nodeIntegration: false, sandbox: true },
        });
        window.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
        await window.loadURL(url);
    } catch (error) {
        dialog.showErrorBox('Ogami Label Studio could not start', error.message);
        app.quit();
    }
}

ipcMain.on('ogami:quit', () => app.quit());
ipcMain.on('ogami:ready', () => setupAutoUpdates());
function paymentPortalUrl() {
    const url = new URL(process.env.OGAMI_PORTAL_URL || 'https://ogami-label.vercel.app');
    if (url.protocol !== 'https:') throw new Error('The payment portal must use HTTPS.');
    return url;
}

ipcMain.handle('ogami:payment-portal', async () => {
    const url = paymentPortalUrl();
    if (portalWindow && !portalWindow.isDestroyed()) {
        portalWindow.focus();
        return;
    }
    portalWindow = new BrowserWindow({
        parent: window, width: 1150, height: 850, title: 'Ogami payment portal',
        webPreferences: { partition: 'persist:ogami-portal', contextIsolation: true, nodeIntegration: false, sandbox: true },
    });
    portalWindow.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
    portalWindow.webContents.on('will-navigate', (event, target) => {
        if (new URL(target).origin !== url.origin) event.preventDefault();
    });
    const closed = new Promise(resolve => portalWindow.once('closed', () => { portalWindow = null; resolve(); }));
    await portalWindow.loadURL(url.toString());
    await closed;
});

ipcMain.handle('ogami:sync-subscription', async () => {
    if (!localRuntime) throw new Error('The local workspace is not ready.');
    const url = new URL('/api/subscription', paymentPortalUrl());
    const portalSession = session.fromPartition('persist:ogami-portal');
    const response = await portalSession.fetch(url.toString(), {
        headers: { Accept: 'application/json' }, credentials: 'include', redirect: 'manual', cache: 'no-store',
    });
    if (response.status === 401 || response.status >= 300 && response.status < 400) {
        throw new Error('Sign in to the payment portal first.');
    }
    if (!response.ok) throw new Error('The payment portal could not be reached.');
    const data = await response.json();
    const encoded = Buffer.from(JSON.stringify(data)).toString('base64');
    const { paths, env } = localRuntime;
    await runPhp(paths.php, ['artisan', 'ogami:sync-desktop-subscription', encoded, '--no-interaction'], paths.project, env);
    return { active_paid: data.active_paid === true };
});
app.whenReady().then(createWindow);
app.on('window-all-closed', () => app.quit());
app.on('before-quit', () => { if (server && server.exitCode === null) server.kill(); });
