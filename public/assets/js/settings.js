import { S, post, adopt, go } from './state.js';
import { t, setLang, getLang } from './i18n.js';
import { h, icon, iconBtn, modal, confirmBox, toast, toastError, errText, num } from './ui.js';
import { refresh } from './actions.js';
import { syncAll } from './sync.js';
import { cleanForEditor } from './mailview.js';
import { redraw } from './main.js';

const field = (label, input, note) => h('label', { class: 'f' }, h('span', null, label), input, note ? h('small', null, note) : null);

export function passwordInput(props = {}) {
  const i = h('input', { type: 'password', required: true, ...props });
  const b = iconBtn('lock', t('show_password'), () => { i.type = i.type === 'password' ? 'text' : 'password'; b.setAttribute('aria-pressed', String(i.type === 'text')); });
  return Object.assign(h('span', { class: 'pw' }, i, b), { input: i });
}

/* ---------- settings window ---------- */

export function openSettings(tab = 'accounts') {
  const body = h('div', { class: 'pane' });
  const tabs = h('div', { class: 'tabs', role: 'tablist' });
  const d = modal(t('settings'), h('div', { class: 'settings' }, tabs, body), { cls: 'wide' });
  const show = (name) => {
    tabs.replaceChildren(...['accounts', 'general', 'security'].map((n) => h('button', { type: 'button', role: 'tab', 'aria-selected': String(n === name), onclick: () => show(n) }, t(`tab_${n}`))));
    body.replaceChildren(...{ accounts: accountsPane, general: generalPane, security: securityPane }[name](d, () => show(name)));
  };
  show(tab);
}

function accountsPane(d, again) {
  return [
    h('ul', { class: 'acclist' }, S.accounts.map((a) => h('li', null,
      h('span', { class: 'dot', style: `background:${a.color}` }),
      h('div', null, h('b', null, a.email), h('small', { class: a.sync_error ? 'bad' : '' }, a.sync_error ? errText({ key: a.sync_error }) : `${a.imap_host} · ${num(a.folders.reduce((s, f) => s + f.total, 0))}`)),
      iconBtn('edit', t('edit'), () => openAccountForm(a, again)),
      iconBtn('trash', t('acc_remove'), async () => {
        if (!(await confirmBox(t('acc_remove_q', { e: a.email }), t('acc_remove_text'), t('acc_remove')))) return;
        try {
          await post('account_delete', { id: a.id });
          toast(t('acc_removed'));
          go({ view: 'inbox' });
          await refresh();
          again();
        } catch (e) { toastError(e); }
      })))),
    h('button', { type: 'button', class: 'btn', onclick: () => openAccountForm(null, again) }, icon('add'), t('add_account')),
  ];
}

function generalPane() {
  const s = S.settings;
  const save = async (patch) => {
    try {
      S.settings = (await post('settings', patch)).settings;
      if (patch.lang) { setLang(patch.lang); redraw(); document.querySelector('dialog.modal')?.close(); openSettings('general'); }
      if (patch.page_size) refresh();
      toast(t('saved_ok'), { ms: 1500 });
    } catch (e) { toastError(e); }
  };
  const select = (key, options, value = s[key]) => h('select', { onchange: (e) => save({ [key]: e.target.value }) }, options.map(([v, l]) => h('option', { value: v, selected: String(v) === String(value) }, l)));
  return [
    field(t('language'), select('lang', [['en', 'English'], ['bn', 'বাংলা']])),
    field(t('undo_send'), select('undo_seconds', [0, 5, 10, 20, 30].map((n) => [n, n ? t('seconds', { n: num(n) }) : t('off')]))),
    field(t('page_size'), select('page_size', [25, 50, 100].map((n) => [n, num(n)]))),
    field(t('ext_images'), select('images', [['ask', t('images_ask')], ['always', t('images_always')]]), t('images_note')),
    h('label', { class: 'f check' }, h('input', {
      type: 'checkbox', checked: s.notify, onchange: async (e) => {
        if (e.target.checked && (!('Notification' in window) || (await Notification.requestPermission()) !== 'granted')) {
          e.target.checked = false;
          return void toast(t('notify_denied'), { error: true });
        }
        save({ notify: e.target.checked });
      },
    }), h('span', null, t('notify'))),
  ];
}

function securityPane() {
  const old = passwordInput({ autocomplete: 'current-password' });
  const a = passwordInput({ autocomplete: 'new-password', minlength: 8 });
  const b = passwordInput({ autocomplete: 'new-password', minlength: 8 });
  const form = h('form', {
    onsubmit: async (e) => {
      e.preventDefault();
      if (a.input.value !== b.input.value) return void toast(t('password_mismatch'), { error: true });
      try {
        adopt(await post('password', { old: old.input.value, new: a.input.value }));
        form.reset();
        toast(t('password_changed'));
      } catch (x) { toastError(x); }
    },
  }, h('h3', null, t('change_password')), field(t('password_old'), old), field(t('password_new'), a), field(t('password_again'), b),
  h('p', { class: 'note' }, t('change_password_note')), h('button', { class: 'btn primary' }, t('save')));
  return [form, h('button', { type: 'button', class: 'btn', onclick: signOut }, icon('logout'), t('logout'))];
}

export async function signOut() {
  try { await post('logout'); } catch (e) { return toastError(e); }
  S.auth = false;
  location.reload();
}

/* ---------- add or edit an account ---------- */

export function openAccountForm(acc = null, after) {
  const editing = !!acc;
  const name = h('input', { type: 'text', value: acc?.name || '', autocomplete: 'name' });
  const email = h('input', { type: 'email', value: acc?.email || '', required: true, autocomplete: 'off', disabled: editing, placeholder: 'name@yourdomain.com' });
  const pass = passwordInput({ autocomplete: 'off', required: !editing });

  // Three kinds of mailbox, one form. For Gmail and Outlook the servers are known; signing in is the hard part.
  const KINDS = {
    webmail: { label: t('kind_webmail'), hint: 'name@yourdomain.com' },
    gmail: { label: 'Gmail', hint: 'name@gmail.com', is: /@(gmail|googlemail)\.com$/i },
    outlook: { label: 'Outlook', hint: 'name@outlook.com', is: /@(outlook|hotmail|live|msn)\.[a-z.]{2,6}$/i },
  };
  let kind = 'webmail';
  let picked = false; // chosen by hand, so typing must not switch it back
  let warned = false;
  const out = (href, label) => h('a', { class: 'btn', href, target: '_blank', rel: 'noopener noreferrer' }, label);
  const steps = h('div', { class: 'steps', hidden: true }, h('p', null, t('gm_intro')), h('ol', null,
    h('li', null, t('gm_step1'), out('https://myaccount.google.com/signinoptions/twosv', t('gm_open1'))),
    h('li', null, t('gm_step2'), out('https://myaccount.google.com/apppasswords', t('gm_open2'))),
    h('li', null, t('gm_step3'))), h('small', null, t('gm_same')));
  const passField = field(t('acc_password'), pass, editing ? t('acc_password_keep') : null);
  const lead = h('p', { class: 'lead' }, t('acc_intro'));
  const kinds = h('div', { class: 'seg', role: 'group', 'aria-label': t('acc_kind') }, Object.entries(KINDS).map(([k, { label }]) =>
    h('button', { type: 'button', dataset: { kind: k }, onclick: () => { picked = true; setKind(k); email.focus(); } }, label)));

  // Outlook: the first time, cithiBox itself has to be registered with Microsoft.
  const redirect = new URL('oauth.html', location.href.split(/[?#]/)[0]).href;
  const appId = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: '1a2b3c4d-1234-1234-1234-123456789abc', 'aria-label': 'Application (client) ID' });
  let registering = false;
  const ms = h('div', { class: 'steps', hidden: true });
  const drawMs = (register) => {
    registering = register;
    ms.replaceChildren(...register ? [h('p', null, t('ms_intro')), h('ol', null,
      h('li', null, t('ms_step1'), out('https://go.microsoft.com/fwlink/?linkid=2083908', t('ms_open'))),
      h('li', null, t('ms_step2')),
      h('li', null, t('ms_step3'), h('span', { class: 'copy' }, h('code', null, redirect), h('button', { type: 'button', class: 'btn', onclick: () => navigator.clipboard.writeText(redirect).then(() => toast(t('copied'), { ms: 1500 })) }, t('copy')))),
      h('li', null, t('ms_step4'), h('span', { class: 'f' }, appId))), h('p', null, t('ms_imap'))]
      : [...!editing || /^ms_/.test(acc.sync_error) ? [h('p', null, t('ms_note')), h('p', null, t('ms_imap'), out('https://outlook.live.com/mail/', t('ms_open_mail')))] : [],
        editing ? h('button', { type: 'button', class: 'btn', onclick: () => microsoft() }, t('ms_again')) : h('button', { type: 'button', class: 'lnk', onclick: () => drawMs(true) }, t('ms_change'))]);
  };

  const label = () => (editing ? t('save') : t(kind === 'outlook' ? 'ms_signin' : 'acc_connect'));
  const setKind = (k) => {
    if (!editing && k !== kind) {      detected = false;
      srv.imap.host.value = srv.smtp.host.value = '';
    }
    kind = k;
    const outlook = k === 'outlook';
    steps.hidden = k !== 'gmail' || (editing && !/^gmail_/.test(acc.sync_error));
    ms.hidden = !outlook;
    if (outlook) drawMs(!editing && !S.ms?.client_id);
    lead.hidden = k !== 'webmail';
    adv.hidden = outlook || (k === 'gmail' && !editing);
    passField.hidden = outlook;
    pass.input.required = !editing && !outlook;
    passField.firstChild.textContent = k === 'gmail' ? 'App Password' : t('acc_password');
    email.placeholder = KINDS[k].hint;
    for (const b of kinds.children) b.setAttribute('aria-pressed', String(b.dataset.kind === k));
    go1.textContent = label();  };
  email.addEventListener('input', () => {
    const k = Object.keys(KINDS).find((x) => KINDS[x].is?.test(email.value.trim()));
    detected = warned = false;
    if ((k || 'webmail') !== kind && (k || !picked)) setKind(k || 'webmail');
  });
  pass.input.addEventListener('input', () => { warned = false; });

  const user = h('input', { type: 'text', value: acc?.username || '', placeholder: t('acc_email'), autocomplete: 'off' });
  const srv = {};
  const server = (p, title) => {
    srv[p] = {
      host: h('input', { type: 'text', value: acc?.[`${p}_host`] || '', 'aria-label': `${title}: ${t('acc_host')}`, spellcheck: 'false' }),
      port: h('input', { type: 'number', min: 1, max: 65535, value: acc?.[`${p}_port`] || (p === 'imap' ? 993 : 465), 'aria-label': `${title}: ${t('acc_port')}` }),
      secure: h('select', { 'aria-label': `${title}: ${t('acc_secure')}` }, [['ssl', 'SSL/TLS'], ['tls', 'STARTTLS'], ['none', t('sec_none')]].map(([v, l]) => h('option', { value: v, selected: v === (acc?.[`${p}_secure`] || 'ssl') }, l))),
    };
    return h('fieldset', null, h('legend', null, title), h('div', { class: 'srv' }, srv[p].host, srv[p].port, srv[p].secure));
  };
  const insecure = h('input', { type: 'checkbox', checked: acc ? !acc.verify_cert : false });
  const adv = h('details', { class: 'adv' }, h('summary', null, t('acc_server')),
    field(t('acc_username'), user), server('imap', t('acc_imap')), server('smtp', t('acc_smtp')),
    h('label', { class: 'f check' }, insecure, h('span', null, t('acc_insecure'), h('small', null, t('acc_insecure_note')))));
  const color = h('input', { type: 'color', value: acc?.color || '#146c2e' });
  const sig = h('div', { class: 'sigbox', contenteditable: 'true', role: 'textbox', 'aria-multiline': 'true', 'aria-label': t('acc_signature'), innerHTML: cleanForEditor(acc?.signature || ''), onpaste: (e) => { const x = e.clipboardData.getData('text/html'); if (x) { e.preventDefault(); document.execCommand('insertHTML', false, cleanForEditor(x)); } } });
  const err = h('p', { class: 'formerr', role: 'alert', hidden: true });
  const skip = h('button', { type: 'button', class: 'lnk', hidden: true, onclick: () => submit(true) }, t('acc_skip_smtp'));
  const go1 = h('button', { class: 'btn primary' }, label());
  let stopWaiting = () => {};
  const restart = h('button', { type: 'button', class: 'lnk', hidden: true, onclick: () => stopWaiting() }, t('ms_restart'));

  let detected = false;
  const fillServers = (f) => { for (const p of ['imap', 'smtp']) for (const k of ['host', 'port', 'secure']) srv[p][k].value = f[`${p}_${k}`]; };
  const fail = (e) => {
    err.textContent = errText(e);
    err.hidden = false;
    skip.hidden = !/^smtp_/.test(e.key || '');
    if (/^(imap|smtp|server)_/.test(e.key || '') && e.key !== 'imap_auth') adv.open = true;
    err.scrollIntoView({ block: 'center' });
  };
  const working = (text) => { go1.disabled = !!text; go1.textContent = text || label(); form.classList.toggle('busy', !!text); };
  const done = async (account) => {
    d.close();
    if (account.warning) toast(t('ms_readonly', { e: account.email }), { error: true, ms: 12000 });
    else toast(editing ? t('saved_ok') : t('acc_added', { e: account.email }));
    await refresh();
    syncAll({ force: true });
    after?.();
  };

  /** Opens Microsoft's sign-in window and waits for public/oauth.html to report back. */
  async function microsoft() {
    err.hidden = true;
    const to = registering ? redirect : S.ms.redirect;
    if (new URL(to).origin !== location.origin) return fail({ key: 'ms_origin', detail: to.replace(/oauth\.html$/, '') });
    const win = window.open('', 'cithibox-ms', 'popup,width=520,height=700'); // now, while the click still counts
    if (!win) return fail({ key: 'ms_popup' });
    try {
      if (registering) {
        S.ms = (await post('ms_setup', { client_id: appId.value, redirect })).ms;
        drawMs(false);
      }
      const { url, state } = await post('ms_start', { email: email.value.trim() });
      win.location = url;
      working(t('ms_waiting'));
      restart.hidden = false;
      const channel = new BroadcastChannel('cithibox-ms');
      const r = await new Promise((ok) => { stopWaiting = () => ok(null); channel.onmessage = (e) => { if (e.data.state === state) ok(e.data); }; });
      channel.close();
      if (!r) return win.close();
      if (r.error) throw { key: r.error === 'access_denied' ? 'ms_cancelled' : 'ms_error', detail: r.error_description || r.error };
      restart.hidden = true;
      working(t('acc_testing'));
      await done((await post('ms_finish', { code: r.code, state, name: name.value.trim(), id: acc?.id })).account);
    } catch (e) {
      win.close();
      fail(e);
    } finally {
      restart.hidden = true;
      working('');
    }
  }
  async function submit(skipSmtp = false) {
    if (kind === 'outlook' && !editing) return microsoft();
    err.hidden = skip.hidden = true;
    try {
      if (!editing && !detected && !srv.imap.host.value.trim()) {
        working(t('acc_finding'));
        const f = await post('detect', { email: email.value.trim(), gmail: kind === 'gmail' });
        if (f.microsoft) { setKind('outlook'); return; } // own domain at Microsoft: show how to sign in there
        fillServers(f);
        detected = true;
        // Never send the password to a server we could not verify without asking first.
        if (f.not_found) return fail({ key: 'server_notfound' });
        if (f.cert_problem) return fail({ key: 'imap_cert' });
        if (kind !== 'gmail' && f.imap_host === 'imap.gmail.com') { setKind('gmail'); fillServers(f); detected = true; }
      }
      if (kind === 'gmail' && !editing && !warned && !/^[a-z]{16}$/i.test(pass.input.value.replace(/\s+/g, ''))) {
        warned = true;
        return fail({ key: 'gmail_app_password' });
      }
      working(t('acc_testing'));
      const body = { name: name.value.trim(), email: email.value.trim(), password: pass.input.value, username: user.value.trim(), verify_cert: !insecure.checked, signature: cleanForEditor(sig.innerHTML), skip_smtp: skipSmtp };
      if (editing) Object.assign(body, { id: acc.id, color: color.value });
      for (const p of ['imap', 'smtp']) for (const k of ['host', 'port', 'secure']) body[`${p}_${k}`] = srv[p][k].value;
      await done((await post('account', body)).account);
    } catch (e) {
      fail(e);
    } finally {
      working('');
    }
  }

  const form = h('form', { class: 'accform', onsubmit: (e) => { e.preventDefault(); submit(); } },
    !editing && kinds, !editing && lead,
    field(t('acc_email'), email), steps, ms, passField, field(t('acc_name'), name),
    editing && h('div', { class: 'f' }, h('span', null, t('acc_signature')), sig), editing && field(t('acc_color'), color),
    err, adv, h('div', { class: 'btns stick' }, skip, restart, h('button', { type: 'button', class: 'btn', onclick: () => d.close() }, t('cancel')), go1));
  const d = modal(t(editing ? 'acc_edit_title' : 'acc_add_title'), form, { onclose: () => stopWaiting() });
  setKind(acc?.auth === 'microsoft' ? 'outlook' : acc?.imap_host === 'imap.gmail.com' ? 'gmail' : 'webmail');
  (editing ? name : email).focus();
}

export const langButton = () => h('button', { type: 'button', class: 'lnk', onclick: () => { setLang(getLang() === 'bn' ? 'en' : 'bn'); redraw(); } }, getLang() === 'bn' ? 'English' : 'বাংলা');
