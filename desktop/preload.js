'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('vaultmindDesktop', {
  isDesktop: true,
  getConfig: () => ipcRenderer.invoke('vaultmind:get-config'),
  testServer: (url) => ipcRenderer.invoke('vaultmind:test-server', url),
  setServerUrl: (url) => ipcRenderer.invoke('vaultmind:set-server-url', url),
  useOfflineMode: () => ipcRenderer.invoke('vaultmind:use-offline-mode'),
  onMenuCommand: (cb) => {
    if (typeof cb !== 'function') return;
    ipcRenderer.on('vaultmind:menu-cmd', (_evt, cmd) => cb(cmd));
  },
});
