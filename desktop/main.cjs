const { app, BrowserWindow, dialog, ipcMain, session, shell } = require('electron');
const { autoUpdater } = require('electron-updater');
const { spawn } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { existsSync, mkdirSync, readFileSync, writeFileSync } = require('node:fs');
const path = require('node:path');

const AUTH_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
const AUTO_SYNC_INTERVAL_MS = 30 * 1000;

let server;
let localUrl;
let window;
let localRuntime;
let updateDownloadRequested = false;
let updatesInitialized = false;
let autoSyncTimer = null;
let syncInFlight = false;
let lastSyncSnapshot = '';
let workspaceVisible = false;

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

function readDesktopConfig(configPath) {
    try {
        return JSON.parse(readFileSync(configPath, 'utf8'));
    } catch {
        return {};
    }
}

function writeDesktopConfig(configPath, data) {
    mkdirSync(path.dirname(configPath), { recursive: true });
    writeFileSync(configPath, JSON.stringify(data, null, 2), { mode: 0o600 });
}

function getKey(configPath) {
    const config = readDesktopConfig(configPath);
    config.appKey ||= `base64:${randomBytes(32).toString('base64')}`;
    writeDesktopConfig(configPath, config);
    return config.appKey;
}

function getStoredAuth(configPath) {
    const config = readDesktopConfig(configPath);
    return config.auth || null;
}

function saveStoredAuth(configPath, auth) {
    const config = readDesktopConfig(configPath);
    if (auth) config.auth = auth;
    else delete config.auth;
    writeDesktopConfig(configPath, config);
}

function loginRequiredAfterUpdate(configPath) {
    if (!app.isPackaged) return false;
    const config = readDesktopConfig(configPath);
    const version = app.getVersion();
    if (config.lastAppVersion !== version) {
        if (config.lastAppVersion || config.auth) config.loginAfterUpdate = true;
        config.lastAppVersion = version;
        writeDesktopConfig(configPath, config);
    }
    return Boolean(config.loginAfterUpdate);
}

function finishUpdateLogin(configPath) {
    const config = readDesktopConfig(configPath);
    if (config.loginAfterUpdate) {
        delete config.loginAfterUpdate;
        writeDesktopConfig(configPath, config);
    }
}

function isAuthValid(auth) {
    if (!auth || !auth.authenticatedAt) return false;
    return (Date.now() - Number(auth.authenticatedAt)) < AUTH_MAX_AGE_MS;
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

function paymentPortalUrl() {
    const url = new URL(process.env.OGAMI_PORTAL_URL || 'https://ogami-label.vercel.app');
    if (url.protocol !== 'https:') throw new Error('The payment portal must use HTTPS.');
    return url;
}

function portalSession() {
    return session.fromPartition('persist:ogami-portal');
}

async function fetchWithTimeout(url, options = {}, timeoutMs = 8000) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
        return await portalSession().fetch(url, { ...options, signal: controller.signal });
    } finally {
        clearTimeout(timer);
    }
}

async function loginToPortal(username, password) {
    const base = paymentPortalUrl();
    let sessionResp;
    try {
        sessionResp = await fetchWithTimeout(new URL('/desktop-auth/session', base).toString(), {
            headers: { Accept: 'application/json' },
            credentials: 'include',
            cache: 'no-store',
        }, 12000);
    } catch {
        throw new Error('No internet connection. Connect to the internet to sign in.');
    }
    if (!sessionResp.ok) {
        throw new Error('Could not reach the Ogami server. Please try again.');
    }
    const sessionData = await sessionResp.json();
    const csrf = sessionData.csrf_token || '';

    const loginResp = await fetchWithTimeout(new URL('/desktop-auth/login', base).toString(), {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
        },
        credentials: 'include',
        redirect: 'manual',
        body: JSON.stringify({ username, password }),
    }, 15000);

    const body = await loginResp.json().catch(() => ({}));
    if (!loginResp.ok) {
        const detail = body?.errors ? Object.values(body.errors)[0]?.[0] : body?.message;
        throw new Error(detail || 'The username or password is incorrect.');
    }
    if (!body?.user) {
        throw new Error('Sign in failed. Please try again.');
    }
    return body.user;
}

async function syncSubscriptionFromPortal({ strict = false, notifyRenderer = true } = {}) {
    if (!localRuntime || syncInFlight) return null;
    syncInFlight = true;
    try {
        const base = paymentPortalUrl();
        const response = await fetchWithTimeout(new URL('/api/subscription', base).toString(), {
            headers: { Accept: 'application/json' },
            credentials: 'include',
            redirect: 'manual',
            cache: 'no-store',
        }, strict ? 12000 : 7000);

        if (response.status === 401 || (response.status >= 300 && response.status < 400)) {
            if (strict) throw new Error('Your session has expired. Sign in again.');
            return { unauthorized: true };
        }
        if (!response.ok) {
            if (strict) throw new Error('The payment portal could not be reached.');
            return null;
        }

        const data = await response.json();
        const storedAuth = getStoredAuth(localRuntime.paths.config);
        const payload = {
            ...data,
            user_name: storedAuth?.name || undefined,
            user_email: storedAuth?.email || undefined,
        };
        const encoded = Buffer.from(JSON.stringify(payload)).toString('base64');
        const { paths, env } = localRuntime;
        await runPhp(paths.php, ['artisan', 'ogami:sync-desktop-subscription', encoded, '--no-interaction'], paths.project, env);

        const snapshot = JSON.stringify({
            active_paid: data.active_paid === true,
            billing_interval: data.billing_interval,
            ends_at: data.ends_at,
            monthly_limit: data.monthly_limit,
            terms_version: data.terms_version,
            terms_accepted_at: data.terms_accepted_at,
        });
        const changed = snapshot !== lastSyncSnapshot;
        lastSyncSnapshot = snapshot;

        if (changed && notifyRenderer && window && !window.isDestroyed()) {
            window.webContents.send('ogami:subscription-updated', {
                active_paid: data.active_paid === true,
                billing_interval: data.billing_interval,
                ends_at: data.ends_at,
            });
        }
        return { active_paid: data.active_paid === true, changed };
    } catch (error) {
        if (strict) throw error;
        return null;
    } finally {
        syncInFlight = false;
    }
}

function startAutoSync() {
    stopAutoSync();
    autoSyncTimer = setInterval(async () => {
        const result = await syncSubscriptionFromPortal({ strict: false, notifyRenderer: true });
        if (result?.unauthorized && localRuntime) {
            saveStoredAuth(localRuntime.paths.config, null);
            await showLoginScreen();
        }
    }, AUTO_SYNC_INTERVAL_MS);
    autoSyncTimer.unref();
}

function stopAutoSync() {
    if (autoSyncTimer) {
        clearInterval(autoSyncTimer);
        autoSyncTimer = null;
    }
}

async function showLoginScreen() {
    workspaceVisible = false;
    stopAutoSync();
    if (!window || window.isDestroyed()) return;
    await window.loadFile(path.join(__dirname, 'login.html'));
}

async function showWorkspace() {
    if (!window || window.isDestroyed() || !localUrl) return;
    await window.loadURL(localUrl);
    workspaceVisible = true;
    startAutoSync();
}

async function createWindow() {
    try {
        localUrl = await startLocalApp();
        window = new BrowserWindow({
            width: 1440, height: 960, minWidth: 1040, minHeight: 700,
            backgroundColor: '#f1f5f9', title: 'Ogami Label Studio',
            icon: app.isPackaged
                ? path.join(process.resourcesPath, 'ogami-icon.ico')
                : path.join(__dirname, 'assets', 'ogami-icon.ico'),
            webPreferences: { preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, nodeIntegration: false, sandbox: true },
        });
        window.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
        window.on('focus', async () => {
            if (!localRuntime || !workspaceVisible) return;
            const auth = getStoredAuth(localRuntime.paths.config);
            if (!isAuthValid(auth)) return;
            await syncSubscriptionFromPortal({ strict: false, notifyRenderer: true });
        });

        const storedAuth = getStoredAuth(localRuntime.paths.config);
        const needsUpdateLogin = loginRequiredAfterUpdate(localRuntime.paths.config);
        if (isAuthValid(storedAuth) && !needsUpdateLogin) {
            const syncResult = await syncSubscriptionFromPortal({ strict: false, notifyRenderer: false });
            if (syncResult?.unauthorized) {
                saveStoredAuth(localRuntime.paths.config, null);
                await showLoginScreen();
            } else {
                await showWorkspace();
            }
        } else {
            await showLoginScreen();
        }
    } catch (error) {
        dialog.showErrorBox('Ogami Label Studio could not start', error.message);
        app.quit();
    }
}

ipcMain.on('ogami:quit', () => app.quit());
ipcMain.on('ogami:ready', () => setupAutoUpdates());

ipcMain.handle('ogami:auth-info', () => {
    if (!localRuntime) return null;
    const auth = getStoredAuth(localRuntime.paths.config);
    return auth ? { username: auth.username, name: auth.name, email: auth.email } : null;
});

ipcMain.handle('ogami:login', async (_event, username, password) => {
    if (!localRuntime) throw new Error('The local workspace is not ready.');
    const user = await loginToPortal(String(username || ''), String(password || ''));
    saveStoredAuth(localRuntime.paths.config, {
        id: user.id,
        username: user.username,
        name: user.name,
        email: user.email,
        authenticatedAt: Date.now(),
    });
    const subscription = await syncSubscriptionFromPortal({ strict: true, notifyRenderer: false });
    if (!subscription) throw new Error('Could not sync your subscription. Please try again.');
    finishUpdateLogin(localRuntime.paths.config);
    await showWorkspace();
    return { ok: true };
});

ipcMain.handle('ogami:logout', async () => {
    stopAutoSync();
    if (localRuntime) {
        saveStoredAuth(localRuntime.paths.config, null);
    }
    try {
        await portalSession().clearStorageData({ storages: ['cookies'] });
    } catch {}
    lastSyncSnapshot = '';
    await showLoginScreen();
    return { ok: true };
});

ipcMain.handle('ogami:payment-portal', async () => {
    const url = paymentPortalUrl();
    url.searchParams.set('page', 'subscription');
    await shell.openExternal(url.toString());
});

ipcMain.handle('ogami:send-support-message', async (_event, message) => {
    const body = String(message ?? '').trim();
    if (!body || body.length > 2000) throw new Error('Enter a message of up to 2,000 characters.');
    const base = paymentPortalUrl();
    const sessionResponse = await fetchWithTimeout(new URL('/desktop-auth/session', base).toString(), {
        headers: { Accept: 'application/json' }, credentials: 'include', cache: 'no-store',
    });
    if (!sessionResponse.ok) throw new Error('Could not reach support. Please try again.');
    const sessionData = await sessionResponse.json();
    if (!sessionData.user) throw new Error('Sign in again to send a support message.');
    const response = await fetchWithTimeout(new URL('/api/client-messages', base).toString(), {
        method: 'POST', credentials: 'include', redirect: 'manual',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': sessionData.csrf_token },
        body: JSON.stringify({ body }),
    }, 12000);
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.message || 'Could not send your message. Please sign in again.');
    return { ok: true };
});

ipcMain.handle('ogami:sync-subscription', async () => {
    if (!localRuntime) throw new Error('The local workspace is not ready.');
    return await syncSubscriptionFromPortal({ strict: true, notifyRenderer: true });
});

app.whenReady().then(createWindow);
app.on('window-all-closed', () => app.quit());
app.on('before-quit', () => {
    stopAutoSync();
    if (server && server.exitCode === null) server.kill();
});
