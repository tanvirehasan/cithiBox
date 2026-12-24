// Shared state, server calls and routing.

const boot = JSON.parse(document.getElementById('boot').textContent);

export const S = {
  setup: boot.setup,
  passkey: boot.passkey,       // there is one to sign in with
  passkeys: boot.passkeys,
  probe: boot.probe,           // where storage/ would show on the web, if it can
  auth: boot.auth,
  desktop: boot.desktop,       // inside the desktop app: no password, no signing out
  csrf: boot.csrf,
  settings: boot.settings,
  accounts: boot.accounts,
  ms: boot.ms,         // our registration with Microsoft
  maxMb: boot.max_mb,
  route: null,
  list: null,       // last list response
  sel: new Set(),   // thread ids ticked in the list
  thread: null,     // open conversation
};

export function adopt(b) {
  Object.assign(S, { setup: b.setup, passkey: b.passkey, passkeys: b.passkeys, probe: b.probe, auth: b.auth, csrf: b.csrf, settings: b.settings, accounts: b.accounts, ms: b.ms, maxMb: b.max_mb });
}

export const account = (id) => S.accounts.find((a) => a.id === +id);

/* ---------- server ---------- */

export class ApiError extends Error {
  constructor(key, detail, status) {
    super(key);
    this.key = key;
    this.detail = detail || '';
    this.status = status;
  }
}

let onSignedOut = () => {};
export const whenSignedOut = (fn) => { onSignedOut = fn; };

async function call(url, opt) {
  let res;
  try {
    res = await fetch(url, opt);
  } catch {
    throw new ApiError('offline');
  }
  const data = await res.json().catch(() => ({ error: 'server' }));
  if (!res.ok || data.error) {
    if (data.error === 'auth' || data.error === 'csrf') onSignedOut();
    throw new ApiError(data.error || 'server', data.detail, res.status);
  }
  return data;
}

export const get = (a, params = {}) => call('api.php?' + new URLSearchParams({ a, ...params }));

export const post = (a, body = {}) => call(`api.php?a=${a}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'X-CSRF': S.csrf },
  body: JSON.stringify(body),
});

/** Uploads one file, reporting progress from 0 to 1. */
export function upload(file, onProgress) {
  return new Promise((ok, fail) => {
    const x = new XMLHttpRequest();
    x.open('POST', 'api.php?a=upload');
    x.setRequestHeader('X-CSRF', S.csrf);
    x.upload.onprogress = (e) => e.lengthComputable && onProgress?.(e.loaded / e.total);
    x.onerror = () => fail(new ApiError('offline'));
    x.onload = () => {
      let d;
      try { d = JSON.parse(x.responseText); } catch { d = { error: 'upload_failed' }; }
      d.error ? fail(new ApiError(d.error, d.detail, x.status)) : ok(d);
    };
    const f = new FormData();
    f.append('file', file);
    x.send(f);
  });
}

/* ---------- routes: #/<account|all>/<view>?p=2&q=words&t=<thread>&m=<message> ---------- */

export function parseRoute() {
  const raw = location.hash.replace(/^#\/?/, '');
  const at = raw.indexOf('?');
  const [acc, view] = (at < 0 ? raw : raw.slice(0, at)).split('/');
  const q = new URLSearchParams(at < 0 ? '' : raw.slice(at + 1));
  const r = { account: +acc || 0, view: view || 'inbox', folder: 0, page: +q.get('p') || 1, q: q.get('q') || '', thread: +q.get('t') || 0, via: +q.get('m') || 0 };
  const f = /^f(\d+)$/.exec(r.view);
  if (f) Object.assign(r, { view: 'folder', folder: +f[1] });
  return r;
}

export function href(r) {
  const q = new URLSearchParams();
  if (r.q) q.set('q', r.q);
  if (r.page > 1) q.set('p', r.page);
  if (r.thread) { q.set('t', r.thread); q.set('m', r.via); }
  const s = q.toString();
  return `#/${r.account || 'all'}/${r.view === 'folder' ? 'f' + r.folder : r.view}${s ? '?' + s : ''}`;
}

export const go = (r) => { location.hash = href(r); };

/** Same list, whatever conversation is open on top of it. */
export const listKey = (r) => [r.account, r.view, r.folder, r.q, r.page].join('|');

/** The role of the folder on screen, also when it was reached as a plain folder. */
export function viewRole(r = S.route) {
  if (r.view !== 'folder') return r.view;
  for (const a of S.accounts) for (const f of a.folders) if (f.id === r.folder) return f.role || 'folder';
  return 'folder';
}
