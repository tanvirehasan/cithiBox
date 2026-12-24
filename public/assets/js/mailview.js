// Shows mail written by strangers. Three independent layers: DOMPurify removes
// active content, the iframe sandbox forbids scripts, and a CSP inside the
// frame blocks every remote request until the reader allows pictures.
import createDOMPurify from '../vendor/purify.js';
import { t } from './i18n.js';
import { h } from './ui.js';

const BAN = ['script', 'iframe', 'frame', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'base', 'meta', 'link', 'audio', 'video', 'svg', 'math', 'dialog'];
const REMOTE = /^\s*(https?:)?\/\//i;
const OWN = /^(api\.php\?a=(upl&t=[0-9a-f]{32}|att&id=\d+&part=[\w.%]+)$|data:image\/(png|jpe?g|gif|webp|bmp);)/i;

const view = createDOMPurify(window);
let found = 0; // remote pictures seen in the current message
let allow = false; // may the current message load them?
view.addHook('afterSanitizeAttributes', (n) => {
  if (n.tagName === 'A' || n.tagName === 'AREA') {
    if (n.hasAttribute('href') && !/^(https?:|mailto:|tel:|#)/i.test(n.getAttribute('href').trim())) n.removeAttribute('href');
    if (n.hasAttribute('href')) n.setAttribute('target', '_blank');
    n.setAttribute('rel', 'noopener noreferrer');
  }
  for (const a of ['src', 'background']) {
    if (!n.hasAttribute?.(a)) continue;
    const v = n.getAttribute(a);
    if (REMOTE.test(v)) {
      found++;
      if (!allow) n.removeAttribute(a); // do not rely on the CSP alone
    } else if (!OWN.test(v)) n.removeAttribute(a); // a relative address would call our own server
  }
  if (/url\(\s*["']?\s*(https?:)?\/\//i.test(n.getAttribute?.('style') || '')) found++;
});

/**
 * For anything that will live in our own page: the compose box, signatures.
 * Remote pictures are parked in data-cb-src and put back when the message is
 * saved or sent (compose.js), because loading them here would tell the sender
 * that their mail is being answered. Only plain formatting survives, so quoted
 * mail cannot lay itself over the app or pose as part of it.
 */
const KEEP_CLASS = /^(gmail_[a-z_]+|cb-(sig|quote)|moz-[a-z-]+|yahoo_quoted|protonmail_quote)$/;
const KEEP_STYLE = /^(color|background-color|font-(family|size|style|weight)|text-(align|indent|decoration(-[a-z]+)?)|line-height|letter-spacing|white-space|vertical-align|list-style-type|direction|width|max-width|height|(margin|padding|border)(-[a-z]+)*)$/;
const strict = createDOMPurify(window);
strict.addHook('afterSanitizeAttributes', (n) => {
  if (n.nodeType !== 1) return;
  n.removeAttribute('background');
  if (n.hasAttribute('class')) {
    const keep = [...n.classList].filter((c) => KEEP_CLASS.test(c));
    if (keep.length) n.className = keep.join(' '); else n.removeAttribute('class');
  }
  if (n.hasAttribute('style')) {
    for (const p of [...n.style]) if (!KEEP_STYLE.test(p) || /url\(/i.test(n.style.getPropertyValue(p))) n.style.removeProperty(p);
    if (!n.style.length) n.removeAttribute('style');
  }
  if (n.tagName === 'IMG') {
    const src = n.getAttribute('src') || '';
    if (/^https?:\/\//i.test(src)) n.setAttribute('data-cb-src', src);
    if (!OWN.test(src)) n.removeAttribute('src');
  }
});
export const cleanForEditor = (html) => strict.sanitize(html, { FORBID_TAGS: [...BAN, 'style', 'title'], FORBID_ATTR: ['id', 'name', 'srcset', 'contenteditable'], ALLOW_DATA_ATTR: false });

const BASE = `
html,body{height:auto!important;min-height:0!important}
body{margin:0!important;padding:2px 0 6px;font:15px/1.6 "Anek Bangla","Nirmala UI",Arial,sans-serif;color:#1c1f1d;overflow-wrap:anywhere;overflow-x:auto;overflow-y:hidden}
img{max-width:100%}img[height]{height:auto}
a[href]{color:#0b57d0}pre{white-space:pre-wrap}
blockquote{margin:0 0 0 .6em;border-left:2px solid #c9d3cc;padding-left:.9em;color:#4b554e}
.cb-more{display:inline-flex;margin:8px 0;padding:0 10px;height:16px;align-items:center;border:0;border-radius:8px;background:#dfe7e1;color:#333;font:700 14px/1 Arial;letter-spacing:1px;cursor:pointer}
.cb-more:hover,.cb-more:focus-visible{background:#c7d4ca}`;

const FONT = () => {
  const u = (f) => new URL(`assets/fonts/${f}`, document.baseURI).href;
  return `@font-face{font-family:"Anek Bangla";src:url("${u('anek-bangla-bengali-wght-normal.woff2')}");font-weight:100 800;unicode-range:U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+25CC}
@font-face{font-family:"Anek Bangla";src:url("${u('anek-bangla-latin-wght-normal.woff2')}");font-weight:100 800;unicode-range:U+0000-00FF,U+2000-206F,U+20AC}`;
};

/** Where the quoted earlier mail starts, for the programs people actually use. */
const QUOTES = '.cb-quote, .gmail_quote_container, .gmail_quote, .yahoo_quoted, .protonmail_quote, blockquote[type="cite"], .moz-cite-prefix, #divRplyFwdMsg, #appendonsend';

function foldQuote(doc) {
  const q = doc.querySelector(QUOTES);
  if (!q) return;
  const before = doc.createRange();
  before.setStart(doc.body, 0);
  before.setEndBefore(q);
  const holder = before.cloneContents();
  if (!holder.textContent.trim() && !holder.querySelector?.('img')) return; // a bare forward: show it
  const tail = [q];
  if (q.matches('#divRplyFwdMsg, #appendonsend, .moz-cite-prefix')) for (let n = q.nextSibling; n; n = n.nextSibling) tail.push(n);
  const wrap = doc.createElement('div');
  wrap.hidden = true;
  const btn = doc.createElement('button');
  btn.type = 'button';
  btn.className = 'cb-more';
  btn.title = t('quoted');
  btn.setAttribute('aria-label', t('quoted'));
  btn.setAttribute('aria-expanded', 'false');
  btn.textContent = '•••';
  btn.addEventListener('click', () => { wrap.hidden = !wrap.hidden; btn.setAttribute('aria-expanded', String(!wrap.hidden)); });
  q.before(btn, wrap);
  wrap.append(...tail);
}

/**
 * @returns {{el: HTMLElement, remote: number}} remote: pictures held back
 */
export function renderMail(html, { images = false, onmailto, onkey } = {}) {
  found = 0;
  allow = images;
  const root = view.sanitize(html, { WHOLE_DOCUMENT: true, RETURN_DOM: true, FORBID_TAGS: BAN, FORBID_ATTR: ['srcset', 'ping', 'action', 'formaction', 'autofocus'] });
  const body = root.querySelector('body') || root;
  const css = [...root.querySelectorAll('style')].map((s) => { const c = s.textContent; s.remove(); if (/url\(\s*["']?\s*(https?:)?\/\//i.test(c)) found++; return c; }).join('\n');
  const remote = found;
  const me = location.origin;
  const api = new URL('api.php', document.baseURI).href; // attachments and inline pictures: nothing else on our server
  const attrs = ['style', 'class', 'dir', 'bgcolor', 'background'].filter((a) => body.hasAttribute(a)).map((a) => ` ${a}="${body.getAttribute(a).replace(/&/g, '&amp;').replace(/"/g, '&quot;')}"`).join('');
  const doc = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src ${api} data:${images ? ' https: http:' : ''}; style-src 'unsafe-inline'; font-src ${me}">
<style>${FONT()}${BASE}</style><style>${css.replace(/<\//g, '<\\/')}</style></head><body${attrs}>${body.innerHTML}</body></html>`;

  const frame = h('iframe', { class: 'mail', title: t('body_label'), sandbox: 'allow-same-origin allow-popups allow-popups-to-escape-sandbox', referrerpolicy: 'no-referrer', srcdoc: doc });
  frame.addEventListener('load', () => {
    const d = frame.contentDocument;
    if (!d?.body) return;
    if (!d.body.textContent.trim() && !d.body.querySelector('img')) {
      const p = d.createElement('p');
      p.style.color = '#5d6860';
      p.textContent = t('empty_body');
      d.body.append(p);
    }
    foldQuote(d);
    d.addEventListener('click', (e) => {
      const a = e.target.closest?.('a[href^="mailto:" i]');
      if (a) { e.preventDefault(); onmailto?.(a.getAttribute('href')); }
    });
    d.addEventListener('keydown', (e) => onkey?.(e));
    const fit = () => { frame.style.height = `${Math.ceil(d.body.getBoundingClientRect().height + (d.body.scrollWidth > d.body.clientWidth + 1 ? 16 : 0))}px`; };
    fit();
    new ResizeObserver(fit).observe(d.body);
  });
  return { el: frame, remote };
}
