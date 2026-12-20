const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('ogamiDesktop', Object.freeze({
    quit: () => ipcRenderer.send('ogami:quit'),
    ready: () => ipcRenderer.send('ogami:ready'),
    openPaymentPortal: () => ipcRenderer.invoke('ogami:payment-portal'),
    syncSubscription: () => ipcRenderer.invoke('ogami:sync-subscription'),
}));
