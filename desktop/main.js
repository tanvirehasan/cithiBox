// cithiBox as a Windows app: its own window, its own PHP, and a place in the tray.
const { app, BrowserWindow, Menu, Notification, Tray, dialog, ipcMain, nativeImage, session, shell } = require('electron');
const fs = require('node:fs');
const path = require('node:path');
const server = require('./server.js');

const PORT = 47615;
const base = app.isPackaged ? process.resourcesPath : path.join(__dirname, 'build');
const icon = nativeImage.createFromPath(path.join(base, app.isPackaged ? 'icon.png' : 'icons/icon.png'));
// Tests point this at a folder of their own. The switch is ignored in the installed app.
if (!app.isPackaged && process.env.CITHIBOX_USER_DATA) app.setPath('userData', process.env.CITHIBOX_USER_DATA);
const home = app.getPath('userData');
const data = path.join(home, 'storage');

let srv;
let win;
let tray;
let quitting = false;

const log = (s) => fs.appendFile(path.join(home, 'desktop.log'), `[${new Date().toISOString()}] ${s}\n`, () => {});
const ours = (url) => { try { return new URL(url).origin === srv.origin; } catch { return false; } };
/** Links in mail open in the person's own browser, and only as web pages or new mail. */
const outside = (url) => { if (/^(https?|mailto):/i.test(url)) shell.openExternal(url); };

function show() {
  if (!win) return;
  if (win.isMinimized()) win.restore();
  win.show();
  win.focus();
}

function guard(contents) {
  contents.setWindowOpenHandler(({ url, frameName }) => {
    // Signing in at Microsoft answers through a window of ours; pictures, PDFs and message sources open in one as well.
    if ((frameName.startsWith('cithibox-ms-') && (url === 'about:blank' || url === '')) || (ours(url) && new URL(url).pathname === '/api.php')) {
      return { action: 'allow', overrideBrowserWindowOptions: { icon, autoHideMenuBar: true, width: 900, height: 760, webPreferences: { preload: undefined } } };
    }
    if (!ours(url)) outside(url);
    return { action: 'deny' };
  });
  contents.on('will-navigate', (e) => {
    const main = contents === win?.webContents;
    if (ours(e.url) || (!main && e.url.startsWith('https://'))) return;
    e.preventDefault();
    outside(e.url);
  });
  contents.on('will-attach-webview', (e) => e.preventDefault());
  contents.on('will-prevent-unload', (e) => {
    const leave = dialog.showMessageBoxSync(win, { type: 'question', buttons: ['Stay', 'Leave'], defaultId: 0, cancelId: 0, message: 'A message is still being written or sent.', detail: 'If you leave now, it may be lost.' });
    if (leave === 1) e.preventDefault(); else quitting = false;
  });
  contents.on('context-menu', (_, p) => {
    const items = [
      ...p.dictionarySuggestions.map((s) => ({ label: s, click: () => contents.replaceMisspelling(s) })),
      ...(p.dictionarySuggestions.length ? [{ type: 'separator' }] : []),
      ...(p.isEditable ? [{ role: 'cut', enabled: p.editFlags.canCut }] : []),
      ...(p.selectionText || p.isEditable ? [{ role: 'copy', enabled: p.editFlags.canCopy }] : []),
      ...(p.isEditable ? [{ role: 'paste', enabled: p.editFlags.canPaste }, { role: 'selectAll' }] : []),
    ];
    if (items.length) Menu.buildFromTemplate(items).popup();
  });
}

function menus() {
  const autostart = { label: 'Start with Windows', type: 'checkbox', checked: app.getLoginItemSettings({ args: ['--hidden'] }).openAtLogin, enabled: app.isPackaged, click: (i) => { app.setLoginItemSettings({ openAtLogin: i.checked, args: ['--hidden'] }); menus(); } };
  const folder = { label: 'Open data folder', click: () => shell.openPath(home) };
  const quit = { label: 'Quit cithiBox', click: () => app.quit() };
  Menu.setApplicationMenu(Menu.buildFromTemplate([{ label: 'File', submenu: [autostart, folder, { type: 'separator' }, quit] }, { role: 'editMenu' }, { role: 'viewMenu' }]));
  tray.setContextMenu(Menu.buildFromTemplate([{ label: 'Open cithiBox', click: show }, autostart, { type: 'separator' }, quit]));
}

/** Once: closing the window is not quitting. */
function explainTray() {
  const mark = path.join(home, 'tray-explained');
  if (fs.existsSync(mark)) return;
  fs.writeFileSync(mark, '');
  new Notification({ title: 'cithiBox is still running', body: 'It keeps checking your mail. To quit, right-click its icon in the tray.', icon }).show();
}

async function run() {
  fs.mkdirSync(data, { recursive: true });
  srv = await server.start({ php: path.join(base, 'php'), app: path.join(base, app.isPackaged ? 'cithibox' : 'app'), data, port: PORT, log });

  const ses = session.defaultSession;
  ses.webRequest.onBeforeSendHeaders({ urls: [`${srv.origin}/*`] }, (d, done) => done({ requestHeaders: { ...d.requestHeaders, [server.HEADER]: srv.secret } }));
  const may = (what, url) => ['notifications', 'clipboard-sanitized-write'].includes(what) && ours(url);
  ses.setPermissionRequestHandler((wc, what, done, d) => done(may(what, d.requestingUrl || wc.getURL())));
  ses.setPermissionCheckHandler((_, what, origin) => may(what, origin));

  win = new BrowserWindow({
    width: 1320, height: 840, minWidth: 380, minHeight: 480, show: false, icon, title: 'cithiBox', backgroundColor: '#eef3ef', autoHideMenuBar: true,
    webPreferences: { preload: path.join(__dirname, 'preload.js'), contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  win.on('close', (e) => {
    if (quitting) return;
    e.preventDefault();
    win.hide();
    explainTray();
  });
  if (!process.argv.includes('--hidden')) win.once('ready-to-show', show);

  tray = new Tray(icon.resize({ width: 16, height: 16, quality: 'best' }));
  tray.setToolTip('cithiBox');
  tray.on('click', show);
  menus();
  ipcMain.on('show', (e) => { if (e.sender === win.webContents) show(); });
  await win.loadURL(`${srv.origin}/`);
}

if (!app.requestSingleInstanceLock()) {
  app.quit();
} else {
  app.setAppUserModelId('io.github.tanvirehasan.cithibox');
  app.on('second-instance', show);
  app.on('web-contents-created', (_, c) => guard(c));
  app.on('before-quit', () => { quitting = true; });
  app.on('will-quit', () => srv?.stop());
  app.on('window-all-closed', () => app.quit());
  app.whenReady().then(run).catch((e) => {
    log(e.stack);
    dialog.showErrorBox('cithiBox cannot start', `${e.message}\n\nDetails are in ${path.join(home, 'desktop.log')}`);
    app.exit(1);
  });
}
