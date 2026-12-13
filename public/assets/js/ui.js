// Small DOM toolkit: elements, icons, menus, dialogs, formatting.
import { t, locale } from './i18n.js';

const PROPS = new Set(['value', 'checked', 'disabled', 'innerHTML', 'textContent', 'hidden', 'indeterminate', 'srcdoc']);

export function h(tag, props, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(props || {})) {
    if (v == null || v === false) continue;
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'class') el.className = v;
    else if (k === 'style') el.style.cssText = v;
    else if (k === 'dataset') Object.assign(el.dataset, v);
    else if (PROPS.has(k)) el[k] = v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  el.append(...kids.flat(Infinity).filter((k) => k != null && k !== false && k !== ''));
  return el;
}

export function icon(name) {
  const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  s.setAttribute('class', 'i');
  s.setAttribute('aria-hidden', 'true');
  const u = document.createElementNS('http://www.w3.org/2000/svg', 'use');
  u.setAttribute('href', `assets/icons.svg#${name}`);
  s.append(u);
  return s;
}

export const iconBtn = (name, label, onclick, props = {}) =>
  h('button', { type: 'button', ...props, class: `ib ${props.class || ''}`, title: label, 'aria-label': label, onclick }, icon(name));

/* ---------- toast ---------- */

let toastEl;
let toastTimer;
/** Returns a function that takes the message away again. */
export function toast(text, { action, onaction, ms = 6000, error = false } = {}) {
  clearTimeout(toastTimer);
  toastEl?.remove();
  const el = toastEl = h('div', { class: `toast${error ? ' err' : ''}`, role: error ? 'alert' : 'status' }, h('span', null, text),
    action && h('button', { type: 'button', onclick: () => { close(); onaction(); } }, action),
    iconBtn('close', t('close'), () => close()));
  const close = () => { el.remove(); if (toastEl === el) clearTimeout(toastTimer); };
  document.body.append(el);
  if (ms) toastTimer = setTimeout(close, ms);
  return close;
}

export function errText(e) {
  const key = `err_${e.key || 'server'}`;
  const s = t(key, { d: e.detail });
  return s === key ? t('err_server') : s;
}
export const toastError = (e) => { if (!['auth', 'csrf'].includes(e.key)) toast(errText(e), { error: true, ms: 9000 }); if (!e.key) console.error(e); };

/* ---------- menu ---------- */

let openMenu;
export function closeMenu() {
  if (!openMenu) return false;
  const { el, anchor, off } = openMenu;
  openMenu = null;
  off();
  el.remove();
  anchor.setAttribute?.('aria-expanded', 'false');
  return true;
}

/** items: {label, icon, onclick, checked, danger, color} | '-' | Element */
export function menu(anchor, items, { align = 'left' } = {}) {
  if (openMenu?.anchor === anchor) return void closeMenu();
  closeMenu();
  const el = h('div', { class: 'menu', role: 'menu' }, items.filter(Boolean).map((it) => {
    if (it === '-') return h('hr');
    if (it instanceof Element) return it;
    return h('button', { type: 'button', role: 'menuitem', class: it.danger ? 'danger' : '', onclick: () => { closeMenu(); it.onclick(); } },
      it.color ? h('span', { class: 'dot', style: `background:${it.color}` }) : it.icon ? icon(it.icon) : it.checked !== undefined ? h('span', { class: 'i' }, it.checked && icon('check')) : null,
      h('span', null, it.label));
  }));
  document.body.append(el);
  const r = anchor.getBoundingClientRect();
  const m = el.getBoundingClientRect();
  const left = align === 'right' ? r.right - m.width : r.left;
  el.style.left = `${Math.max(8, Math.min(left, innerWidth - m.width - 8))}px`;
  el.style.top = r.bottom + m.height + 8 < innerHeight ? `${r.bottom + 4}px` : `${Math.max(8, r.top - m.height - 4)}px`;
  const away = (e) => { if (!el.contains(e.target) && !anchor.contains(e.target)) closeMenu(); };
  const key = (e) => {
    if (e.key === 'Escape') { e.stopPropagation(); closeMenu(); anchor.focus?.(); }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      const b = [...el.querySelectorAll('button')];
      b[(b.indexOf(document.activeElement) + (e.key === 'ArrowDown' ? 1 : -1) + b.length) % b.length]?.focus();
    }
  };
  addEventListener('pointerdown', away, true);
  addEventListener('keydown', key, true);
  anchor.setAttribute?.('aria-expanded', 'true');
  openMenu = { el, anchor, off: () => { removeEventListener('pointerdown', away, true); removeEventListener('keydown', key, true); } };
  el.querySelector('button')?.focus({ preventScroll: true });
  return el;
}

/* ---------- dialogs ---------- */

/** bare: the body brings its own heading and close button */
export function modal(title, body, { cls = '', onclose, locked = false, bare = false } = {}) {
  const d = h('dialog', { class: `modal ${cls}`, 'aria-label': title },
    !bare && h('header', null, h('h2', null, title), !locked && iconBtn('close', t('close'), () => d.close())), body);
  d.addEventListener('close', () => { d.remove(); onclose?.(); });
  if (locked) d.addEventListener('cancel', (e) => e.preventDefault());
  document.body.append(d);
  d.showModal();
  return d;
}

export function confirmBox(title, text, ok, { danger = true } = {}) {
  return new Promise((done) => {
    let yes = false;
    const d = modal(title, h('div', { class: 'confirm' }, text && h('p', null, text), h('div', { class: 'btns' },
      h('button', { type: 'button', class: 'btn', onclick: () => d.close() }, t('cancel')),
      h('button', { type: 'button', class: `btn ${danger ? 'danger' : 'primary'}`, onclick: () => { yes = true; d.close(); } }, ok))),
    { cls: 'small', onclose: () => done(yes) });
  });
}

/* ---------- form fields ---------- */

export const field = (label, input, note) => h('label', { class: 'f' }, h('span', null, label), input, note ? h('small', null, note) : null);

export function passwordInput(props = {}) {
  const i = h('input', { type: 'password', required: true, ...props });
  const b = iconBtn('eye', t('show_password'), () => {
    const show = i.type === 'password';
    i.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', String(show));
    b.replaceChildren(icon(show ? 'eye-off' : 'eye'));
  });
  return Object.assign(h('span', { class: 'pw' }, i, b), { input: i });
}

/* ---------- formatting ---------- */

const cache = new Map();
function dtf(key, opt) {
  const k = locale() + key;
  if (!cache.has(k)) cache.set(k, new Intl.DateTimeFormat(locale(), opt));
  return cache.get(k);
}
export const num = (n) => new Intl.NumberFormat(locale()).format(n);

export function shortDate(ts) {
  const d = new Date(ts * 1000);
  const now = new Date();
  if (d.toDateString() === now.toDateString()) return dtf('time', { hour: 'numeric', minute: '2-digit' }).format(d);
  if (d.getFullYear() === now.getFullYear()) return dtf('day', { day: 'numeric', month: 'short' }).format(d);
  return dtf('old', { day: '2-digit', month: '2-digit', year: '2-digit' }).format(d);
}
export const fullDate = (ts) => dtf('full', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(ts * 1000));
export const quoteDate = (ts) => new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(ts * 1000));

export function size(b) {
  const u = ['B', 'KB', 'MB', 'GB'];
  let i = 0;
  while (b >= 1024 && i < 3) { b /= 1024; i++; }
  return `${num(i < 2 ? Math.round(b) : Math.round(b * 10) / 10)} ${u[i]}`;
}

const TINTS = ['#b3261e', '#0b57d0', '#146c2e', '#7b4bb7', '#9a5b00', '#00677f', '#a8306f', '#5b6236'];
const seg = new Intl.Segmenter('bn', { granularity: 'grapheme' });
export function avatar(name, email) {
  const src = name || email || '?';
  let n = 0;
  for (const c of email || src) n = (n * 31 + c.codePointAt(0)) >>> 0;
  const first = [...seg.segment(src.replace(/^["'(\s]+/, '') || '?')][0].segment.toLocaleUpperCase();
  return h('span', { class: 'avatar', 'aria-hidden': 'true', style: `background:${TINTS[n % TINTS.length]}` }, first);
}

export const personLabel = (p) => p.n || p.e;
