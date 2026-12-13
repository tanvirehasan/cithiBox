import { S, href } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, num, errText } from './ui.js';
import { openSettings } from './settings.js';
import { openAccountForm } from './accountform.js';
import { compose } from './compose.js';

export const VIEW_ICON = { inbox: 'inbox', unread: 'unread', starred: 'star', sent: 'send', drafts: 'draft', archive: 'archive', all: 'all-mail', junk: 'spam', trash: 'trash' };
const MAIN = ['inbox', 'starred', 'sent', 'drafts'];
const REST = ['unread', 'archive', 'all', 'junk', 'trash'];

const store = { get: (k) => localStorage.getItem(k) === '1', set: (k, v) => localStorage.setItem(k, v ? '1' : '0') };
export const progress = new Map(); // account id -> messages still to fetch

export function folderLabel(f) {
  return f.role && t(f.role) !== f.role ? t(f.role) : f.name;
}

function counts(accountId, view) {
  let n = 0;
  for (const a of S.accounts) {
    if (accountId && a.id !== accountId) continue;
    for (const f of a.folders) {
      if (view === 'drafts' && f.role === 'drafts') n += f.drafts || 0;
      if ((view === 'inbox' || view === 'junk') && f.role === view) n += f.unread;
    }
  }
  return n;
}

function item(route, ic, label, n, { color, bold = true, cls = '' } = {}) {
  const r = S.route;
  const on = r && r.view === route.view && (r.account || 0) === (route.account || 0) && (r.folder || 0) === (route.folder || 0);
  return h('a', { class: `nav ${on ? 'on' : ''} ${n && bold ? 'has' : ''} ${cls}`, href: href({ ...route, page: 1 }), 'aria-current': on ? 'page' : null, title: label, onclick: () => closeDrawer() },
    color ? h('span', { class: 'dot', style: `background:${color}` }) : icon(on && ic === 'star' ? 'star-fill' : ic),
    h('span', { class: 'nm' }, label), n ? h('span', { class: 'n' }, num(n)) : null);
}

export function drawSidebar() {
  const side = document.querySelector('.side');
  if (!side) return;
  const top = side.scrollTop;
  const restOpen = store.get('cb.more') || REST.includes(S.route?.view) && !S.route.account;
  const many = S.accounts.length > 1;

  side.replaceChildren(
    h('button', { type: 'button', class: 'compose', onclick: () => { closeDrawer(); compose(); }, disabled: !S.accounts.length }, icon('edit'), h('span', null, t('compose'))),
    h('nav', { 'aria-label': t('all_accounts') },
      MAIN.map((v) => item({ view: v }, VIEW_ICON[v], t(v), counts(0, v))),
      restOpen && REST.map((v) => item({ view: v }, VIEW_ICON[v], t(v), counts(0, v))),
      h('button', { type: 'button', class: 'nav quiet', 'aria-expanded': String(!!restOpen), onclick: () => { store.set('cb.more', !restOpen); drawSidebar(); } }, icon(restOpen ? 'up' : 'down'), h('span', { class: 'nm' }, restOpen ? t('fewer_folders') : t('more_folders')))),
    h('div', { class: 'side-h' }, h('h2', null, t('accounts')), iconBtn('add', t('add_account'), () => openAccountForm())),
    h('nav', { 'aria-label': t('accounts') }, S.accounts.map((a) => accountBlock(a, many))),
  );
  side.scrollTop = top;
}

function accountBlock(a, many) {
  const here = S.route?.account === a.id || a.folders.some((f) => f.id === S.route?.folder);
  const key = `cb.acc${a.id}`;
  const open = here || store.get(key) || !many;
  const left = progress.get(a.id);
  const order = ['inbox', 'starred', 'sent', 'drafts', 'archive', 'junk', 'trash'];
  const special = a.folders.filter((f) => f.role).sort((x, y) => order.indexOf(x.role) - order.indexOf(y.role));
  const custom = a.folders.filter((f) => !f.role);
  return h('div', { class: 'acc' },
    h('div', { class: 'acc-row' },
      item({ account: a.id, view: 'inbox' }, '', a.email, counts(a.id, 'inbox'), { color: a.color }),
      many && iconBtn(open ? 'up' : 'down', t('folders_of', { n: a.email }), () => { store.set(key, !open); drawSidebar(); }, { class: 'sm', 'aria-expanded': String(!!open) })),
    a.sync_error ? h('button', { type: 'button', class: 'acc-err', onclick: () => openSettings('accounts') }, icon('error'), errText({ key: a.sync_error })) : null,
    left ? h('p', { class: 'acc-sync', role: 'status' }, h('span', { class: 'spin' }), t('importing', { n: num(left) })) : null,
    open && h('div', { class: 'sub' }, [...special.filter((f) => f.role !== 'inbox'), ...custom].map((f) =>
      item({ account: a.id, view: f.role || 'folder', folder: f.role ? 0 : f.id }, VIEW_ICON[f.role] || 'folder', folderLabel(f), f.role === 'drafts' ? f.drafts : f.role === 'sent' || f.role === 'trash' ? 0 : f.unread))));
}

export function toggleDrawer() {
  const b = document.body.classList;
  if (innerWidth < 900) b.toggle('drawer');
  else { b.toggle('narrow'); store.set('cb.narrow', b.contains('narrow')); }
}
export const closeDrawer = () => document.body.classList.remove('drawer');
