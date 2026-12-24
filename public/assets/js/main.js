import { S, adopt, post, parseRoute, href, go, listKey, whenSignedOut } from './state.js';
import { t, getLang } from './i18n.js';
import { h, icon, iconBtn, menu, closeMenu, toast, passwordInput } from './ui.js';
import { drawSidebar, toggleDrawer, closeDrawer } from './sidebar.js';
import { loadList, drawList, moveCursor, cursorRow, toggleCursor, openCursor, chosen, neighbour } from './list.js';
import { openThread, closeThread } from './thread.js';
import { act } from './actions.js';
import { compose } from './compose.js';
import { openSettings, langButton, signOut } from './settings.js';
import { openAccountForm } from './accountform.js';
import { startSync, stopSync } from './sync.js';

const app = document.getElementById('app');

/* ---------- signing in ---------- */

function gate() {
  const setup = S.setup;
  const a = passwordInput({ autocomplete: setup ? 'new-password' : 'current-password', minlength: setup ? 8 : null, id: 'pw' });
  const b = setup ? passwordInput({ autocomplete: 'new-password', id: 'pw2' }) : null;
  const code = setup && S.setupCode ? h('input', { type: 'text', id: 'code', required: true, autocomplete: 'off', spellcheck: 'false', autocapitalize: 'characters', placeholder: 'XXXX-XXXX-XXXX' }) : null;
  const err = h('p', { class: 'formerr', role: 'alert', hidden: true });
  const go1 = h('button', { class: 'btn primary' }, t(setup ? 'start' : 'login'));
  const fail = (s) => { err.textContent = s; err.hidden = false; a.input.focus(); };
  app.replaceChildren(h('main', { class: 'gate' },
    h('form', {
      onsubmit: async (e) => {
        e.preventDefault();
        if (b && a.input.value !== b.input.value) return fail(t('password_mismatch'));
        go1.disabled = true;
        try {
          adopt(await post(setup ? 'setup' : 'login', { password: a.input.value, code: code?.value, lang: getLang() }));
          enter();
        } catch (x) {
          const key = `err_${x.key}`;
          fail(t(key, { d: x.detail }) === key ? t('err_server') : t(key, { d: x.detail }));
          go1.disabled = false;
        }
      },
    },
    h('img', { src: 'assets/logo.svg', alt: '', width: 56, height: 56 }), h('p', { class: 'word' }, 'cithi', h('b', null, 'Box')), h('p', { class: 'tag-line' }, t('tagline')),
    h('h1', null, t(setup ? 'setup_title' : 'login_title')), setup && h('p', null, t('setup_text')),
    code && h('label', { class: 'f' }, h('span', null, t('setup_code')), code, h('small', null, t('setup_code_d'))),
    h('label', { class: 'f' }, h('span', null, t(setup ? 'password_new' : 'password')), a), b && h('label', { class: 'f' }, h('span', null, t('password_again')), b), err, go1, langButton())));
  document.title = 'cithiBox';
  (code || a.input).focus();
  checkExposure();
}

/** If the server's private folder can be fetched from the web, say so where it cannot be missed. */
async function checkExposure() {
  if (!S.probe || document.querySelector('.exposed')) return;
  try {
    const r = await fetch(S.probe, { cache: 'no-store', credentials: 'omit' });
    if (r.ok && (await r.text()).startsWith('cithibox-probe')) document.body.prepend(h('div', { class: 'exposed', role: 'alert' }, icon('error'), h('span', null, t('exposed'))));
  } catch {
    // not reachable, as it should be
  }
}
whenSignedOut(() => {
  if (!S.auth) return;
  stopSync();
  location.reload(); // also picks up a fresh CSRF token
});

/* ---------- the shell ---------- */

function shell() {
  const q = h('input', { type: 'search', id: 'q', placeholder: t('search'), 'aria-label': t('search'), value: S.route?.q || '', enterkeyhint: 'search', spellcheck: 'false' });
  const clear = iconBtn('close', t('close'), () => { q.value = ''; clear.hidden = true; if (S.route.view === 'search') go({ account: S.route.account, view: 'inbox' }); else q.focus(); }, { class: 'clear' });
  clear.hidden = !q.value;
  q.addEventListener('input', () => { clear.hidden = !q.value; });
  const find = h('form', { class: 'find', role: 'search', onsubmit: (e) => { e.preventDefault(); search(q.value); } },
    iconBtn('search', t('s_go'), null, { type: 'submit' }), q, clear, iconBtn('tune', t('search_options'), () => searchPanel(find, q)));
  app.replaceChildren(
    h('header', { class: 'top' },
      iconBtn('menu', t('menu'), toggleDrawer, { class: 'burger' }),
      h('a', { class: 'brand', href: '#/all/inbox' }, h('img', { src: 'assets/logo.svg', alt: '', width: 30, height: 30 }), h('span', null, 'cithi', h('b', null, 'Box'))),
      find,
      h('div', { class: 'right' }, iconBtn('settings', t('settings'), () => openSettings(S.accounts.length ? 'general' : 'accounts')), iconBtn('logout', t('logout'), signOut))),
    h('aside', { class: 'side' }),
    h('div', { class: 'scrim', onclick: closeDrawer }),
    h('main', { class: 'card' }, h('section', { class: 'listview' }), h('section', { class: 'threadview', hidden: true })),
    h('button', { type: 'button', class: 'fab', 'aria-label': t('compose'), onclick: () => compose() }, icon('edit'), h('span', null, t('compose'))),
    h('div', { class: 'composers' }));
}

function search(text) {
  const s = text.trim();
  go(s ? { account: S.route.account, view: 'search', q: s } : { account: S.route.account, view: 'inbox' });
}

function searchPanel(anchor, q) {
  const f = { from: h('input'), to: h('input'), subject: h('input'), words: h('input'), after: h('input', { type: 'date' }), before: h('input', { type: 'date' }), attach: h('input', { type: 'checkbox' }), unread: h('input', { type: 'checkbox' }) };
  const wrap = (v) => (/\s/.test(v) ? `"${v.replace(/"/g, '')}"` : v);
  const run = (e) => {
    e.preventDefault();
    const v = (k) => f[k].value.trim();
    const parts = [...['from', 'to', 'subject'].filter(v).map((k) => `${k}:${wrap(v(k))}`), v('words'), v('after') && `after:${v('after')}`, v('before') && `before:${v('before')}`, f.attach.checked && 'has:attachment', f.unread.checked && 'is:unread'].filter(Boolean);
    closeMenu();
    if (parts.length) { q.value = parts.join(' '); search(q.value); }
  };
  const row = (k) => h('label', null, h('span', null, t(`s_${k}`)), f[k]);
  const el = menu(anchor, [h('form', { class: 'spanel', onsubmit: run }, row('from'), row('to'), row('subject'), row('words'), h('div', { class: 'two' }, row('after'), row('before')),
    h('div', { class: 'two' }, h('label', { class: 'c' }, f.attach, t('s_attach')), h('label', { class: 'c' }, f.unread, t('s_unread'))), h('button', { class: 'btn primary' }, t('s_go')))]);
  if (el) f.from.focus();
}

/* ---------- routing ---------- */

let shownList = '';
let shownThread = '';

function route() {
  closeMenu();
  const r = S.route = parseRoute();
  const lv = document.querySelector('.listview');
  const tv = document.querySelector('.threadview');
  if (!lv) return;
  const q = document.getElementById('q');
  if (document.activeElement !== q || r.view === 'search') q.value = r.q;
  document.querySelector('.find .clear').hidden = !q.value;
  drawSidebar();

  const key = listKey(r);
  if (key !== shownList) { shownList = key; loadList(); }
  lv.hidden = !!r.thread;
  tv.hidden = !r.thread;
  const tk = r.thread ? `${r.thread}/${r.via}` : '';
  if (tk !== shownThread) {
    shownThread = tk;
    r.thread ? openThread() : closeThread();
  }
  if (!r.thread) drawList();
}

/** Rebuild everything, e.g. after a language change. */
export function redraw() {
  if (!S.auth) return gate();
  shownThread = '';
  const open = document.querySelector('.composers');
  shell();
  if (open) document.querySelector('.composers').replaceWith(open); // half-written mail survives
  route();
}

function enter() {
  if (localStorage.getItem('cb.narrow') === '1') document.body.classList.add('narrow');
  if (!location.hash) history.replaceState(null, '', href({ view: 'inbox' }));
  shell();
  route();
  startSync();
  checkExposure();
  if (!S.accounts.length) openAccountForm();
}

addEventListener('hashchange', () => { if (S.auth) route(); });

/* ---------- keyboard, as in Gmail ---------- */

document.addEventListener('keydown', (e) => {
  if (!S.auth || e.ctrlKey || e.metaKey || e.altKey || document.querySelector('dialog[open], .menu')) return;
  if (e.target.closest?.('input, textarea, select, [contenteditable]')) return;
  const th = S.route.thread;
  const rows = th ? S.list?.rows.filter((r) => r.thread === th) || [] : chosen().length ? chosen() : [cursorRow()].filter(Boolean);
  const last = () => S.thread?.messages.filter((m) => !m.draft).at(-1)?.id;
  const step = (d) => { const n = neighbour(d); if (n) go({ ...S.route, thread: n.thread, via: n.last }); };
  const keys = {
    c: () => compose(),
    '/': () => document.getElementById('q').focus(),
    j: () => (th ? step(1) : moveCursor(1)),
    k: () => (th ? step(-1) : moveCursor(-1)),
    ArrowDown: () => !th && moveCursor(1),
    ArrowUp: () => !th && moveCursor(-1),
    x: () => !th && toggleCursor(),
    o: () => !th && openCursor(),
    Enter: () => !th && !e.target.closest?.('a, button') && openCursor(),
    u: () => th && go({ ...S.route, thread: 0 }),
    Escape: () => (th ? go({ ...S.route, thread: 0 }) : S.sel.size && (S.sel.clear(), drawList())),
    e: () => act('archive', rows),
    '#': () => act('trash', rows),
    Delete: () => act('trash', rows),
    '!': () => act('junk', rows),
    s: () => act(rows.every((r) => r.starred) ? 'unstar' : 'star', rows),
    I: () => act('read', rows),
    U: () => act('unread', rows),
    r: () => last() && compose({ mode: 'reply', id: last() }),
    a: () => last() && compose({ mode: 'replyall', id: last() }),
    f: () => last() && compose({ mode: 'forward', id: last() }),
  };
  const fn = keys[e.key];
  if (fn) {
    const used = fn();
    if (used !== false) e.preventDefault();
  }
});

addEventListener('unhandledrejection', (e) => { console.error(e.reason); toast(t('err_server'), { error: true }); });

S.auth ? enter() : gate();
