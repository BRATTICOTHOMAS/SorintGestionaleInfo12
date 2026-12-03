'use strict';

const { app, BrowserWindow, Menu, ipcMain, session, shell } = require('electron');
const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');
const path = require('node:path');

const APP_TITLE = 'VaultMind AI — Enterprise Knowledge Vault & Secure AI';
const CONFIG_FILENAME = 'vaultmind-config.json';
const PROBE_TIMEOUT_MS = 3500;
const LOCAL_INDEX_FILE = path.resolve(__dirname, '..', 'index.html');
const DESKTOP_CSP = [
  "default-src 'self'",
  "script-src 'self' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net",
  "style-src 'self' https://fonts.googleapis.com 'unsafe-inline'",
  "font-src 'self' https://fonts.gstatic.com",
  "img-src 'self' data: blob:",
  "connect-src 'self' http://127.0.0.1:* http://localhost:* https://cdnjs.cloudflare.com https://cdn.jsdelivr.net",
  "worker-src 'self' blob: https://cdnjs.cloudflare.com",
  "frame-ancestors 'none'",
  "base-uri 'self'",
  "form-action 'self'",
].join('; ');

let mainWindow = null;

function getConfigPath() {
  return path.join(app.getPath('userData'), CONFIG_FILENAME);
}

function normalizeServerUrl(rawUrl) {
  const trimmed = String(rawUrl || '').trim();
  if (!trimmed) return '';
  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
      return '';
    }
    return parsed.toString().replace(/\/+$/, '');
  } catch {
    return '';
  }
}

function readConfig() {
  try {
    const raw = fs.readFileSync(getConfigPath(), 'utf8');
    const parsed = JSON.parse(raw);
    const serverUrl = normalizeServerUrl(parsed && parsed.serverUrl);
    return {
      serverUrl,
      mode: serverUrl ? 'server' : 'offline',
      version: app.getVersion(),
    };
  } catch {
    return {
      serverUrl: '',
      mode: 'offline',
      version: app.getVersion(),
    };
  }
}

function writeConfig(serverUrl) {
  const cleanUrl = normalizeServerUrl(serverUrl);
  const payload = { serverUrl: cleanUrl };
  fs.mkdirSync(path.dirname(getConfigPath()), { recursive: true });
  fs.writeFileSync(getConfigPath(), JSON.stringify(payload, null, 2), 'utf8');
  return {
    serverUrl: cleanUrl,
    mode: cleanUrl ? 'server' : 'offline',
    version: app.getVersion(),
  };
}

function probeServerUrl(rawUrl) {
  const baseUrl = normalizeServerUrl(rawUrl);
  if (!baseUrl) {
    return Promise.resolve({ reachable: false, reason: 'URL non valido (usa http:// o https://)' });
  }

  let probeTarget;
  try {
    probeTarget = new URL(`${baseUrl}/api/auth.php`);
  } catch {
    return Promise.resolve({ reachable: false, reason: 'URL endpoint non valido' });
  }

  const client = probeTarget.protocol === 'https:' ? https : http;

  return new Promise((resolve) => {
    let settled = false;
    const finish = (res) => {
      if (settled) return;
      settled = true;
      resolve(res);
    };

    const req = client.request(
      probeTarget,
      { method: 'GET', timeout: PROBE_TIMEOUT_MS, headers: { Accept: 'application/json' } },
      (res) => {
        const status = res.statusCode || 0;
        let body = '';
        res.setEncoding('utf8');
        res.on('data', (chunk) => {
          if (body.length < 32768) body += chunk;
        });
        res.on('end', () => {
          if (![200, 401, 503].includes(status)) {
            finish({ reachable: false, reason: `HTTP ${status}` });
            return;
          }
          try {
            const data = JSON.parse(body);
            if (data && typeof data === 'object') {
              finish({ reachable: true });
              return;
            }
          } catch {
            // Non-JSON payload
          }
          finish({ reachable: false, reason: 'Risposta API JSON non valida' });
        });
      }
    );

    req.on('timeout', () => {
      req.destroy();
      finish({ reachable: false, reason: 'Timeout connessione server' });
    });

    req.on('error', (err) => {
      finish({ reachable: false, reason: err?.code || err?.message || 'Errore di rete' });
    });

    req.end();
  });
}

function loadOfflineFallback(win) {
  if (!win || win.isDestroyed()) return Promise.resolve();
  const localIndex = path.join(__dirname, '..', 'index.html');
  return win.loadFile(localIndex);
}

async function navigateConfiguredTarget(win) {
  const cfg = readConfig();
  if (cfg.serverUrl) {
    const probe = await probeServerUrl(cfg.serverUrl);
    if (probe.reachable) {
      await win.loadURL(cfg.serverUrl);
      return;
    }
  }
  await loadOfflineFallback(win);
}

function sendMenuCommand(cmd) {
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.webContents.send('vaultmind:menu-cmd', cmd);
  }
}

function buildAppMenu() {
  const template = [
    {
      label: 'VaultMind',
      submenu: [
        { label: 'Dashboard', click: () => sendMenuCommand('view:dashboard') },
        { label: 'Il mio Profilo & 2FA', click: () => sendMenuCommand('view:profile') },
        { label: 'Control Room Attività', click: () => sendMenuCommand('view:activity') },
        { label: 'Impostazioni', click: () => sendMenuCommand('view:settings') },
        { type: 'separator' },
        {
          label: 'Passa a Modalità Locale Offline',
          click: async () => {
            writeConfig('');
            if (mainWindow && !mainWindow.isDestroyed()) {
              await loadOfflineFallback(mainWindow);
            }
          },
        },
        { type: 'separator' },
        { role: 'quit', label: 'Esci' },
      ],
    },
    {
      label: 'Modifica',
      submenu: [
        { role: 'undo', label: 'Annulla' },
        { role: 'redo', label: 'Ripeti' },
        { type: 'separator' },
        { role: 'cut', label: 'Taglia' },
        { role: 'copy', label: 'Copia' },
        { role: 'paste', label: 'Incolla' },
        { role: 'selectAll', label: 'Seleziona tutto' },
      ],
    },
    {
      label: 'Visualizza',
      submenu: [
        { label: 'Apri/Chiudi Assistente AI', accelerator: 'CmdOrCtrl+J', click: () => sendMenuCommand('ai:toggle') },
        { type: 'separator' },
        { role: 'reload', label: 'Ricarica' },
        { role: 'togglefullscreen', label: 'Schermo intero' },
      ],
    },
  ];
  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

function isAllowedNavigationTarget(targetUrl) {
  try {
    const parsed = new URL(targetUrl);
    if (parsed.protocol === 'file:') {
      const targetPath = path.resolve(decodeURIComponent(parsed.pathname.replace(/^\/([A-Za-z]:)/, '$1')));
      return targetPath === LOCAL_INDEX_FILE;
    }
    const cfg = readConfig();
    if (!cfg.serverUrl) return false;
    const allowedOrigin = new URL(cfg.serverUrl).origin;
    return parsed.origin === allowedOrigin;
  } catch {
    return false;
  }
}

function applyDesktopSecuritySessionHeaders() {
  session.defaultSession.webRequest.onHeadersReceived((details, callback) => {
    const headers = Object.assign({}, details.responseHeaders || {});
    headers['Content-Security-Policy'] = [DESKTOP_CSP];
    headers['X-Content-Type-Options'] = ['nosniff'];
    headers['X-Frame-Options'] = ['DENY'];
    headers['Referrer-Policy'] = ['strict-origin-when-cross-origin'];
    callback({ responseHeaders: headers });
  });
}

function createMainWindow() {
  mainWindow = new BrowserWindow({
    width: 1366,
    height: 840,
    minWidth: 1080,
    minHeight: 700,
    title: APP_TITLE,
    icon: path.join(__dirname, 'icon.png'),
    backgroundColor: '#0b1120',
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webSecurity: true,
      allowRunningInsecureContent: false,
      devTools: !app.isPackaged,
    },
  });

  mainWindow.webContents.on('will-navigate', (event, navigationUrl) => {
    if (!isAllowedNavigationTarget(navigationUrl)) {
      event.preventDefault();
    }
  });

  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    try {
      const parsed = new URL(url);
      if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
        shell.openExternal(parsed.toString());
      }
    } catch {
      // Ignore malformed URLs
    }
    return { action: 'deny' };
  });

  if (app.isPackaged) {
    mainWindow.webContents.on('before-input-event', (event, input) => {
      const key = String(input.key || '').toUpperCase();
      if (key === 'F12' || ((input.control || input.meta) && input.shift && ['I', 'J', 'C'].includes(key))) {
        event.preventDefault();
      }
    });
    mainWindow.webContents.on('devtools-opened', () => {
      mainWindow?.webContents.closeDevTools();
    });
  }

  mainWindow.webContents.on('did-fail-load', (_event, _errCode, _errDesc, validatedUrl) => {
    if (validatedUrl && !validatedUrl.startsWith('file://')) {
      loadOfflineFallback(mainWindow);
    }
  });

  navigateConfiguredTarget(mainWindow);
}

ipcMain.handle('vaultmind:get-config', () => readConfig());

ipcMain.handle('vaultmind:test-server', (_event, url) => probeServerUrl(url));

ipcMain.handle('vaultmind:set-server-url', async (_event, url) => {
  const cleanUrl = normalizeServerUrl(url);
  if (!cleanUrl) {
    return { ok: false, reason: 'URL non valido' };
  }
  const probe = await probeServerUrl(cleanUrl);
  if (!probe.reachable) {
    return { ok: false, reason: probe.reason || 'Server non raggiungibile' };
  }
  const nextCfg = writeConfig(cleanUrl);
  if (mainWindow && !mainWindow.isDestroyed()) {
    await mainWindow.loadURL(cleanUrl);
  }
  return { ok: true, config: nextCfg };
});

ipcMain.handle('vaultmind:use-offline-mode', async () => {
  const nextCfg = writeConfig('');
  if (mainWindow && !mainWindow.isDestroyed()) {
    await loadOfflineFallback(mainWindow);
  }
  return { ok: true, config: nextCfg };
});

app.whenReady().then(() => {
  applyDesktopSecuritySessionHeaders();
  buildAppMenu();
  createMainWindow();

  app.on('activate', () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createMainWindow();
    }
  });
});

app.on('window-all-closed', () => {
  if (process.platform !== 'darwin') {
    app.quit();
  }
});
