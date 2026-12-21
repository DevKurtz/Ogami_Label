const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('ogamiDesktop', Object.freeze({
    quit: () => ipcRenderer.send('ogami:quit'),
    ready: () => ipcRenderer.send('ogami:ready'),
    getAuthInfo: () => ipcRenderer.invoke('ogami:auth-info'),
    login: (username, password) => ipcRenderer.invoke('ogami:login', username, password),
    logout: () => ipcRenderer.invoke('ogami:logout'),
    openPaymentPortal: () => ipcRenderer.invoke('ogami:payment-portal'),
    sendSupportMessage: (message) => ipcRenderer.invoke('ogami:send-support-message', message),
    syncSubscription: () => ipcRenderer.invoke('ogami:sync-subscription'),
    onSubscriptionUpdated: (callback) => {
        const handler = (_event, payload) => callback(payload);
        ipcRenderer.on('ogami:subscription-updated', handler);
        return () => ipcRenderer.removeListener('ogami:subscription-updated', handler);
    },
}));
