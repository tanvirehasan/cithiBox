import { S, get, post, href, go, viewRole, account, listKey } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, menu, num, shortDate, fullDate, toastError, confirmBox } from './ui.js';
import { act, busy, moveTargets, enqueue } from './actions.js';
import { syncAll } from './sync.js';
import { folderLabel, VIEW_ICON, progress } from './sidebar.js';
import { compose } from './compose.js';
import { openAccountForm } from './accountform.js';

let seq = 0;
let cursor = -1;

/** quiet: keep the old rows on screen until the new ones are here */
export async function loadList({ quiet = false } = {}) {
  const r = S.route;
  const mine = ++seq;
  if (!quiet) {
    S.list = null;
    S.sel.clear();
    cursor = -1;
    drawList();
  }
  try {
    const list = await get('list', { view: r.view, account: r.account, folder: r.folder, q: r.q, page: r.page });
    if (mine !== seq || (quiet && busy())) return; // superseded, or about to change again
    S.list = list;
    const here = new Set(list.rows.map((x) => x.thread));
    S.sel.forEach((id) => here.has(id) || S.sel.delete(id));
    drawList();
  } catch (e) {
    if (mine !== seq) return;
    if (!quiet) { S.list = { rows: [], total: 0, page: 1, size: 50 }; drawList(); }
    toastError(e);
  }
}

export const chosen = () => (S.list?.rows || []).filter((r) => S.sel.has(r.thread));

export function title() {
  const r = S.route;
  if (r.view === 'search') return t('search_results');
  if (r.view === 'folder') for (const a of S.accounts) for (const f of a.folders) if (f.id === r.folder) return folderLabel(f);
  return t(r.view);
}

/** Buttons that make sense for a set of rows in the current folder; used by the list and by an open conversation. */
export function actionButtons(rows, { compact = false } = {}) {
  const role = viewRole();
  const on = (op, o) => () => act(op, rows(), o);
  const bin = role === 'trash' || role === 'junk';
  const b = [];
  if (bin) {
    b.push(h('button', { type: 'button', class: 'tb', onclick: on('delete') }, t('a_delete')));
    b.push(h('button', { type: 'button', class: 'tb', onclick: on('inbox') }, role === 'junk' ? t('a_notjunk') : t('a_inbox')));
    if (role === 'junk') b.push(iconBtn('trash', t('a_trash'), on('trash')));
  } else {
    if (role === 'archive') b.push(iconBtn('unarchive', t('a_inbox'), on('inbox')));
    else if (!['sent', 'drafts'].includes(role)) b.push(iconBtn('archive', t('a_archive'), on('archive')));
    if (!['sent', 'drafts'].includes(role)) b.push(iconBtn('spam', t('a_junk'), on('junk')));
    b.push(iconBtn('trash', t('a_trash'), on('trash')));
  }
  if (role !== 'drafts') {
    b.push(h('span', { class: 'sep' }));
    const unseen = compact || rows().every((r) => r.seen);
    b.push(iconBtn(unseen ? 'unread' : 'read', t(unseen ? 'a_unread' : 'a_read'), on(unseen ? 'unread' : 'read')));
    b.push(iconBtn('move', t('a_move'), (e) => moveMenu(e.currentTarget, rows())));
  }
  return b;
}

function moveMenu(anchor, rows) {
  const targets = moveTargets(rows);
  if (!targets) return void menu(anchor, [h('p', { class: 'note' }, t('move_one_account'))]);
  menu(anchor, targets.filter((f) => f.role !== viewRole()).map((f) => ({ label: folderLabel(f), icon: VIEW_ICON[f.role] || 'folder', onclick: () => act('move', rows, { folder: { id: f.id, name: folderLabel(f) } }) })));
}

function pager() {
  const { page, size, total } = S.list || { page: 1, size: 50, total: 0 };
  if (!total) return null;
  const last = Math.ceil(total / size);
  const a = (page - 1) * size + 1;
  return h('div', { class: 'pager' },
    h('span', { class: 'range' }, t('range', { a: num(a), b: num(Math.min(total, page * size)), n: num(total) })),
    iconBtn('prev', t('newer'), () => go({ ...S.route, page: page - 1 }), { disabled: page <= 1 }),
    iconBtn('next', t('older'), () => go({ ...S.route, page: page + 1 }), { disabled: page >= last }));
}

function selectMenu(anchor) {
  const pick = (fn) => () => { S.sel = new Set(S.list.rows.filter(fn).map((r) => r.thread)); drawList(); };
  menu(anchor, [
    { label: t('sel_all'), onclick: pick(() => true) },
    { label: t('sel_none'), onclick: pick(() => false) },
    { label: t('sel_read'), onclick: pick((r) => r.seen) },
    { label: t('sel_unread'), onclick: pick((r) => !r.seen) },
    { label: t('sel_starred'), onclick: pick((r) => r.starred) },
  ]);
}

async function emptyFolder(role) {
  if (!(await confirmBox(t('empty_q'), t('empty_text'), t(`empty_${role}`)))) return;
  S.list = { ...S.list, rows: [], total: 0 };
  drawList();
  enqueue(() => post('empty', { role, account: S.route.account })).catch(toastError);
}

function toolbar() {
  const rows = S.list?.rows || [];
  const sel = chosen();
  const all = rows.length > 0 && sel.length === rows.length;
  const role = viewRole();
  return h('div', { class: 'toolbar' },
    h('div', { class: 'selbox' },
      iconBtn(all ? 'box-on' : sel.length ? 'box-some' : 'box', t('select'), () => { S.sel = new Set(sel.length ? [] : rows.map((r) => r.thread)); drawList(); }, { disabled: !rows.length, role: 'checkbox', 'aria-checked': all ? 'true' : sel.length ? 'mixed' : 'false' }),
      iconBtn('down', t('select'), (e) => selectMenu(e.currentTarget), { class: 'sm thin', disabled: !rows.length })),
    sel.length
      ? [actionButtons(chosen), h('span', { class: 'seln' }, t('selected_n', { n: num(sel.length) }))]
      : [iconBtn('refresh', t('refresh'), () => syncAll({ force: true, loud: true }), { class: 'refresh' }),
        iconBtn('more', t('a_more'), (e) => menu(e.currentTarget, [
          { label: t('mark_all_read'), icon: 'read', onclick: () => act('read', rows.filter((r) => !r.seen)) },
          (role === 'trash' || role === 'junk') && S.route.view !== 'folder' && { label: t(`empty_${role}`), icon: 'trash-forever', danger: true, onclick: () => emptyFolder(role) },
        ]), { disabled: !rows.length }),
        h('h1', null, title(), S.route.account && account(S.route.account) ? h('small', null, account(S.route.account).email) : null)],
    pager());
}

function people(r) {
  if (r.draft && r.count < 2) return [h('span', { class: 'is-draft' }, t('draft')), r.people.length ? `, ${r.people.map((p) => p.n).join(', ')}` : ''];
  if (!r.people.length) return [t('no_recipient')];
  // Long conversations: first, …, last two. Enough to recognise it.
  const p = r.people.length > 3 ? [r.people[0], null, ...r.people.slice(-2)] : r.people;
  const out = [r.to ? t('to_prefix') : ''];
  p.forEach((x, i) => {
    if (i) out.push(x && p[i - 1] ? ', ' : ' ');
    out.push(x ? h('span', { class: x.draft ? 'is-draft' : x.u ? 'u' : '' }, x.draft ? t('draft') : x.me ? t('me') : r.people.length > 1 ? x.n.split(' ')[0] : x.n) : '…');
  });
  return out;
}

function rowEl(r, i, showDot) {
  const a = account(r.account);
  const sel = S.sel.has(r.thread);
  const spanning = ['search', 'starred', 'all', 'unread'].includes(S.route.view);
  const role = viewRole();
  const bin = role === 'trash' || role === 'junk';
  const tags = spanning ? r.labels.filter((l) => l.role !== 'archive') : [];
  const open = (e) => {
    if (!r.draft || e.ctrlKey || e.metaKey) return;
    e.preventDefault();
    compose({ mode: 'draft', id: r.last });
  };
  return h('li', { class: `row${r.seen ? '' : ' unread'}${sel ? ' sel' : ''}${i === cursor ? ' cur' : ''}`, dataset: { i } },
    iconBtn(sel ? 'box-on' : 'box', t('select'), (e) => toggle(i, e.shiftKey), { class: 'chk', role: 'checkbox', 'aria-checked': String(sel) }),
    iconBtn(r.starred ? 'star-fill' : 'star', t(r.starred ? 'a_unstar' : 'a_star'), () => act(r.starred ? 'unstar' : 'star', [r]), { class: `star${r.starred ? ' on' : ''}`, 'aria-pressed': String(r.starred) }),
    h('a', { class: 'open', href: href({ ...S.route, thread: r.thread, via: r.last }), onclick: open },
      showDot && a ? h('span', { class: 'dot', style: `background:${a.color}`, title: a.email }) : null,
      h('span', { class: 'who' }, people(r), r.count > 1 ? h('span', { class: 'cnt' }, num(r.count)) : null),
      h('span', { class: 'what' },
        tags.map((l) => h('span', { class: 'tag' }, folderLabel(l))),
        h('b', null, r.subject || t('no_subject')), r.snippet ? h('span', { class: 'snip' }, h('span', { class: 'dash' }, ' — '), r.snippet) : null),
      r.attach ? h('span', { class: 'clip', title: t('has_attachment') }, icon('attach')) : null,
      h('time', { title: fullDate(r.date) }, shortDate(r.date))),
    h('div', { class: 'quick' },
      bin ? iconBtn('inbox', t('a_inbox'), () => act('inbox', [r])) : !['sent', 'drafts', 'archive'].includes(role) ? iconBtn('archive', t('a_archive'), () => act('archive', [r])) : null,
      bin ? iconBtn('trash-forever', t('a_delete'), () => act('delete', [r])) : iconBtn('trash', t('a_trash'), () => act('trash', [r])),
      role !== 'drafts' ? iconBtn(r.seen ? 'unread' : 'read', t(r.seen ? 'a_unread' : 'a_read'), () => act(r.seen ? 'unread' : 'read', [r])) : null));
}

let anchorRow = -1;
function toggle(i, range) {
  const rows = S.list.rows;
  const on = !S.sel.has(rows[i].thread);
  const [a, b] = range && anchorRow >= 0 ? [Math.min(anchorRow, i), Math.max(anchorRow, i)] : [i, i];
  for (let k = a; k <= b; k++) S.sel[on ? 'add' : 'delete'](rows[k].thread);
  anchorRow = i;
  drawList();
}

function emptyState() {
  if (!S.accounts.length) return h('div', { class: 'empty' }, h('img', { src: 'assets/logo.svg', alt: '' }), h('p', null, t('e_noaccount')), h('button', { type: 'button', class: 'btn primary', onclick: () => openAccountForm() }, t('add_account')));
  const importing = [...progress.values()].some((n) => n) || S.accounts.some((a) => !a.synced_at && !a.sync_error);
  const key = `e_${viewRole()}`;
  return h('div', { class: 'empty' }, icon(VIEW_ICON[viewRole()] || (S.route.view === 'search' ? 'search' : 'folder')), h('p', null, importing && S.route.view !== 'search' ? t('e_importing') : t(key) === key ? t('e_other') : t(key)));
}

let drawnKey = '';
export function drawList() {
  const box = document.querySelector('.listview');
  if (!box) return;
  const old = box.querySelector('.rows');
  const key = listKey(S.route);
  const top = key === drawnKey ? old?.scrollTop || 0 : 0;
  const focus = box.contains(document.activeElement) ? { i: document.activeElement.closest('.row')?.dataset.i, cls: document.activeElement.className } : null;
  drawnKey = key;
  const rows = S.list?.rows;
  const showDot = !S.route.account && S.route.view !== 'folder' && S.accounts.length > 1;
  const body = !S.list ? h('div', { class: 'rows loading', 'aria-busy': 'true' }, Array.from({ length: 12 }, () => h('div', { class: 'ghost' })))
    : rows.length ? h('ul', { class: 'rows', 'aria-label': title() }, rows.map((r, i) => rowEl(r, i, showDot)))
      : h('div', { class: 'rows' }, emptyState());
  box.replaceChildren(toolbar(), body);
  body.scrollTop = top;
  if (focus?.i !== undefined) body.querySelector(`[data-i="${focus.i}"] ${'.' + focus.cls.trim().split(/\s+/)[focus.cls.startsWith('ib') ? 1 : 0]}`)?.focus({ preventScroll: true });
  document.body.classList.toggle('selecting', S.sel.size > 0);
  const n = S.accounts.reduce((s, a) => s + a.folders.reduce((x, f) => x + (f.role === 'inbox' ? f.unread : 0), 0), 0);
  document.title = `${n ? `(${num(n)}) ` : ''}${title()} – cithiBox`;
}

/** Keyboard cursor. */
export function moveCursor(d) {
  const rows = S.list?.rows;
  if (!rows?.length) return;
  cursor = Math.max(0, Math.min(rows.length - 1, cursor + d));
  drawList();
  document.querySelector('.row.cur')?.scrollIntoView({ block: 'nearest' });
}
export const cursorRow = () => S.list?.rows[cursor];
export const toggleCursor = () => { if (cursorRow()) toggle(cursor, false); };
export function openCursor() {
  document.querySelector('.row.cur a.open')?.click();
}

/** The conversation before or after the open one, within this page. */
export function neighbour(d) {
  const i = S.list?.rows.findIndex((r) => r.thread === S.route.thread) ?? -1;
  const r = i >= 0 && S.list.rows[i + d];
  return r && !r.draft ? r : null;
}
