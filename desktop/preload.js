const { contextBridge, ipcRenderer } = require('electron');
// All the page may ask of the app: to come to the front when a notification is clicked.
contextBridge.exposeInMainWorld('cithiboxApp', { show: () => ipcRenderer.send('show') });
