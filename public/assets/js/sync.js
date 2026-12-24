// Keeps the local copy current: at start, every minute, and when the tab is shown again.
import { S, post } from './state.js';
import { t } from './i18n.js';
import { toast, toastError } from './ui.js';
import { refresh, busy } from './actions.js';
import { drawSidebar, progress } from './sidebar.js';
import { openThread } from './thread.js';

const EVERY = 60_000;
const running = new Set();
let last = 0;
let timer;

async function syncAccount(id, force) {
  if (running.has(id)) return false;
  running.add(id);
  let changed = false;
  try {
    for (let r = { done: false }; !r.done;) {
      r = await post('sync', { id, force });
      force = false;
      const before = progress.get(id) || 0;
      progress.set(id, r.pending);
      if (r.new.length) {
        announce(r.new);
        if (S.route.thread && r.new.some((m) => m.thread === S.route.thread)) openThread({ keep: true });
      }
      if (r.changed || before !== r.pending) {
        changed = true;
        if (!busy()) await refresh();
      }
    }
  } finally {
    running.delete(id);
    progress.delete(id);
  }
  return changed;
}

/** loud: started by the person, so say how it went */
export async function syncAll({ force = false, loud = false } = {}) {
  last = Date.now();
  clearTimeout(timer);
  timer = setTimeout(() => syncAll(), EVERY);
  if (!S.accounts.length) return;
  document.body.classList.add('syncing');
  const res = await Promise.allSettled(S.accounts.map((a) => syncAccount(a.id, force)));
  document.body.classList.remove('syncing');
  const bad = res.find((r) => r.status === 'rejected');
  // Background trouble shows next to the account in the sidebar, not as a popup every minute.
  if (bad || S.accounts.some((a) => a.sync_error)) await refresh(); else drawSidebar();
  if (loud) bad ? toastError(bad.reason) : toast(t('checked'), { ms: 2000 });
}

function announce(list) {
  if (!S.settings.notify || !document.hidden || !('Notification' in window) || Notification.permission !== 'granted') return;
  for (const m of list.slice(0, 3)) {
    const n = new Notification(m.from || t('new_mail'), { body: m.subject || t('no_subject'), icon: 'assets/logo.svg', tag: `cb-${m.thread}` });
    n.onclick = () => { window.cithiboxApp?.show(); window.focus(); location.hash = '#/all/inbox'; n.close(); };
  }
}

export function startSync() {
  syncAll();
  document.addEventListener('visibilitychange', () => { if (!document.hidden && S.auth && Date.now() - last > EVERY) syncAll(); });
}
export const stopSync = () => clearTimeout(timer);
