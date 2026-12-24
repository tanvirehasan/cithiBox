// The window for adding a mailbox or changing one.
import { S, post } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, modal, toast, errText, field, passwordInput } from './ui.js';
import { refresh } from './actions.js';
import { syncAll } from './sync.js';
import { cleanForEditor } from './mailview.js';

const GMAIL = 'imap.gmail.com';
const KINDS = {
  webmail: { label: () => t('kind_webmail'), hint: 'name@yourdomain.com' },
  gmail: { label: () => 'Gmail', hint: 'name@gmail.com', is: /@(gmail|googlemail)\.com$/i },
  outlook: { label: () => 'Outlook', hint: 'name@outlook.com', is: /@(outlook|hotmail|live|msn)\.[a-z.]{2,6}$/i },
};

const mark = (kind) => h('span', { class: 'mark' }, kind === 'webmail' ? h('img', { src: 'assets/logo.svg', alt: '' }) : icon(`mark-${kind}`));

/** One numbered instruction, with a link to the page where it is done. */
const step = (title, text, { link, extra } = {}) => h('li', null,
  h('div', null, h('b', null, title), h('small', null, text), extra),
  link && h('a', { class: 'btn', href: link, target: '_blank', rel: 'noopener noreferrer', 'aria-label': `${t('open_link')}: ${title}` }, t('open_link'), icon('external')));

export function openAccountForm(acc = null, after) {
  const editing = !!acc;
  let kind = acc?.auth === 'microsoft' ? 'outlook' : acc?.imap_host === GMAIL ? 'gmail' : 'webmail';
  let picked = false;      // chosen by hand, so typing must not switch it back
  let detected = false;    // the server fields hold an answer for this address
  let warned = false;      // already said that this is no App Password
  let registering = false; // the Outlook steps on screen are the ones for registering cithiBox
  let stopWaiting = () => {};

  /* ---------- what is asked of everyone ---------- */

  // "new-password" keeps the browser from filling in a mailbox that was added before.
  const email = h('input', { type: 'email', name: 'mailbox-address', value: acc?.email || '', required: true, autocomplete: 'off', spellcheck: 'false' });
  const taken = h('small', { class: 'bad', hidden: true });
  const pass = passwordInput({ autocomplete: 'new-password' });
  const passField = field(t('acc_password'), pass, ' ');
  const name = h('input', { type: 'text', value: acc ? acc.name : S.accounts.at(-1)?.name || '', autocomplete: 'name' });
  const exists = () => !editing && kind !== 'outlook' && S.accounts.some((a) => a.email === email.value.trim().toLowerCase());

  /* ---------- servers, for webmail ---------- */

  const user = h('input', { type: 'text', value: acc?.username || '', placeholder: t('acc_email'), autocomplete: 'off', spellcheck: 'false' });
  const srv = {};
  const server = (p, title) => {
    srv[p] = {
      host: h('input', { type: 'text', value: acc?.[`${p}_host`] || '', placeholder: t('acc_host'), 'aria-label': `${title}: ${t('acc_host')}`, spellcheck: 'false' }),
      port: h('input', { type: 'number', min: 1, max: 65535, value: acc?.[`${p}_port`] || (p === 'imap' ? 993 : 465), 'aria-label': `${title}: ${t('acc_port')}` }),
      secure: h('select', { 'aria-label': `${title}: ${t('acc_secure')}` }, [['ssl', 'SSL/TLS'], ['tls', 'STARTTLS'], ['none', t('sec_none')]].map(([v, l]) => h('option', { value: v, selected: v === (acc?.[`${p}_secure`] || 'ssl') }, l))),
    };
    return h('fieldset', null, h('legend', null, title), h('div', { class: 'srv' }, srv[p].host, srv[p].port, srv[p].secure));
  };
  const insecure = h('input', { type: 'checkbox', checked: acc ? !acc.verify_cert : false });
  const advState = h('span', null, editing ? acc.imap_host : t('acc_auto'));
  const adv = h('details', { class: 'adv' }, h('summary', null, h('b', null, t('acc_server')), advState, icon('down')),
    h('div', null, field(t('acc_username'), user), server('imap', t('acc_imap')), server('smtp', t('acc_smtp')),
      h('label', { class: 'f check' }, insecure, h('span', null, t('acc_insecure'), h('small', null, t('acc_insecure_note'))))));
  const fillServers = (f) => {
    for (const p of ['imap', 'smtp']) for (const k of ['host', 'port', 'secure']) srv[p][k].value = f[`${p}_${k}`];
    advState.textContent = f.not_found ? '' : f.imap_host;
  };

  /* ---------- how to get in, for Gmail and Outlook ---------- */

  const gmail = h('ol', { class: 'steps' },
    step(t('gm_step1'), t('gm_step1_d'), { link: 'https://myaccount.google.com/signinoptions/twosv' }),
    step(t('gm_step2'), t('gm_step2_d'), { link: 'https://myaccount.google.com/apppasswords' }));

  const redirect = new URL('oauth.html', location.href.split(/[?#]/)[0]).href;
  const appId = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: '1a2b3c4d-1234-1234-1234-123456789abc', 'aria-label': 'Application (client) ID' });
  const outlook = h('div', { class: 'outlook' });
  const drawOutlook = (register) => {
    registering = register;
    const imap = step(t('ms_imap'), t('ms_imap_d'), { link: 'https://outlook.live.com/mail/' });
    const copy = h('button', { type: 'button', class: 'btn', onclick: () => navigator.clipboard.writeText(redirect).then(() => { copy.textContent = t('copied'); setTimeout(() => { copy.textContent = t('copy'); }, 1800); }) }, t('copy'));
    if (register) {
      outlook.replaceChildren(h('p', { class: 'why' }, h('b', null, t('ms_intro')), h('small', null, t('ms_intro_d'))), h('ol', { class: 'steps' },
        step(t('ms_step1'), t('ms_step1_d'), { link: 'https://go.microsoft.com/fwlink/?linkid=2083908' }),
        step(t('ms_step2'), t('ms_step2_d')),
        step(t('ms_step3'), t('ms_step3_d'), { extra: h('span', { class: 'copy' }, h('code', null, redirect), copy) }),
        step(t('ms_step4'), t('ms_step4_d'), { extra: h('span', { class: 'f' }, appId) }),
        imap));
    } else if (editing) {
      outlook.replaceChildren(...[/^ms_/.test(acc.sync_error) && h('ul', { class: 'steps' }, imap),
        h('button', { type: 'button', class: 'btn', onclick: () => microsoft() }, t('ms_again'))].filter(Boolean));
    } else {
      outlook.replaceChildren(h('ul', { class: 'steps' }, imap), h('button', { type: 'button', class: 'lnk', onclick: () => drawOutlook(true) }, t('ms_change')));
    }
  };

  /* ---------- choosing the kind ---------- */

  const title = h(editing ? 'h2' : 'h3', null, editing ? t('acc_edit_title') : '');
  const lead = h('p', null, editing ? acc.email : '');
  const kinds = h('div', { class: 'kinds', role: 'group', 'aria-label': t('acc_kind') }, Object.keys(KINDS).map((k) =>
    h('button', { type: 'button', class: 'kind', dataset: { kind: k }, onclick: () => { picked = true; setKind(k); email.focus(); } },
      mark(k), h('span', null, h('b', null, KINDS[k].label()), h('small', null, t(`kind_${k}_d`))))));

  const setKind = (k) => {
    if (!editing && k !== kind) {
      detected = false;
      srv.imap.host.value = srv.smtp.host.value = '';
      advState.textContent = t('acc_auto');
      hush();
    }
    kind = k;
    if (!editing) {
      title.textContent = t(`head_${k}`);
      lead.textContent = t(`lead_${k}`);
    }
    gmail.hidden = k !== 'gmail' || (editing && !/^gmail_/.test(acc.sync_error));
    outlook.hidden = k !== 'outlook';
    if (k === 'outlook') drawOutlook(!editing && !S.ms?.client_id);
    adv.hidden = k === 'outlook' || (k === 'gmail' && !editing);
    passField.hidden = k === 'outlook';
    pass.input.required = !editing && k !== 'outlook';
    passField.firstChild.textContent = k === 'gmail' ? 'App Password' : t('acc_password');
    passField.lastChild.textContent = editing ? t('acc_password_keep') : k === 'gmail' ? t('gm_password_d') : '';
    email.placeholder = KINDS[k].hint;
    for (const b of kinds.children) b.setAttribute('aria-pressed', String(b.dataset.kind === k));
    go.textContent = label();
    checkTaken();
  };
  const checkTaken = () => {
    taken.hidden = !exists();
    taken.textContent = taken.hidden ? '' : t('err_account_exists', { d: email.value.trim() });
  };
  email.addEventListener('input', () => {
    const k = Object.keys(KINDS).find((x) => KINDS[x].is?.test(email.value.trim()));
    detected = warned = false;
    if ((k || 'webmail') !== kind && (k || !picked)) setKind(k || 'webmail');
    else checkTaken();
  });
  pass.input.addEventListener('input', () => { warned = false; });

  /* ---------- editing only ---------- */

  const color = h('input', { type: 'color', value: acc?.color || '#146c2e' });
  const sig = h('div', { class: 'sigbox', contenteditable: 'true', role: 'textbox', 'aria-multiline': 'true', 'aria-label': t('acc_signature'), innerHTML: cleanForEditor(acc?.signature || ''), onpaste: (e) => { const x = e.clipboardData.getData('text/html'); if (x) { e.preventDefault(); document.execCommand('insertHTML', false, cleanForEditor(x)); } } });

  /* ---------- the bottom bar: what is going on, and the buttons ---------- */

  const label = () => t(editing ? 'save' : kind === 'outlook' ? 'ms_signin' : 'acc_connect');
  const go = h('button', { class: 'btn primary' });
  const status = h('p', { class: 'status', role: 'status' });
  const errBox = h('span');
  const skip = h('button', { type: 'button', class: 'lnk', hidden: true, onclick: () => submit(true) }, t('acc_skip_smtp'));
  const err = h('div', { class: 'formerr', role: 'alert', hidden: true }, icon('error'), errBox, skip);
  const restart = h('button', { type: 'button', class: 'lnk', hidden: true, onclick: () => stopWaiting() }, t('ms_restart'));

  const hush = () => { err.hidden = skip.hidden = true; };
  const fail = (e) => {
    errBox.textContent = errText(e);
    skip.hidden = !/^smtp_/.test(e.key || '');
    err.hidden = false;
    if (/^(imap|smtp|server)_/.test(e.key || '') && e.key !== 'imap_auth') adv.open = true;
  };
  const working = (text) => {
    go.disabled = !!text;
    form.classList.toggle('busy', !!text);
    status.replaceChildren(...text ? [h('span', { class: 'spin' }), h('span', null, text)] : []);
  };
  const done = async (account) => {
    d.close();
    if (account.warning) toast(t('ms_readonly', { e: account.email }), { error: true, ms: 12000 });
    else toast(editing ? t('saved_ok') : t('acc_added', { e: account.email }));
    await refresh();
    syncAll({ force: true });
    after?.();
  };

  /* ---------- connecting ---------- */

  /** Opens Microsoft's sign-in window and waits for public/oauth.html to report back. */
  async function microsoft() {
    hush();
    const to = registering ? redirect : S.ms.redirect;
    if (new URL(to).origin !== location.origin) return fail({ key: 'ms_origin', detail: to.replace(/oauth\.html$/, '') });
    const win = window.open('', `cithibox-ms-${Date.now()}`, 'popup,width=520,height=700'); // now, while the click still counts
    if (!win) return fail({ key: 'ms_popup' });
    try {
      if (registering) {
        S.ms = (await post('ms_setup', { client_id: appId.value, redirect })).ms;
        drawOutlook(false);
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
    hush();
    if (exists()) return email.focus(); // the field already says so
    try {
      if (!editing && !detected && !srv.imap.host.value.trim()) {
        working(t('acc_finding'));
        const f = await post('detect', { email: email.value.trim(), gmail: kind === 'gmail' });
        if (f.microsoft) return setKind('outlook'); // own domain at Microsoft: show how to sign in there
        if (f.imap_host === GMAIL) setKind('gmail');
        fillServers(f);
        detected = true;
        // Never send the password to a server we could not verify without asking first.
        if (f.not_found) return fail({ key: 'server_notfound' });
        if (f.cert_problem) return fail({ key: 'imap_cert' });
      }
      if (kind === 'gmail' && !editing && !warned && !/^[a-z]{16}$/i.test(pass.input.value.replace(/\s+/g, ''))) {
        warned = true;
        return fail({ key: 'gmail_app_password' });
      }
      working(editing ? t('acc_testing') : t('acc_found', { h: srv.imap.host.value }));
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

  /* ---------- putting it together ---------- */

  const emailField = field(t('acc_email'), email);
  emailField.append(taken);
  const form = h('form', { class: 'accform', onsubmit: (e) => { e.preventDefault(); submit(); } },
    h('header', null, editing && mark(kind), h('div', null, title, lead)),
    h('div', { class: 'fbody' },
      !editing && emailField, gmail, outlook, passField,
      field(t('acc_name'), name, t('acc_name_d')),
      editing && h('div', { class: 'f' }, h('span', null, t('acc_signature')), sig),
      editing && field(t('acc_color'), color),
      adv),
    err,
    h('footer', null, status, restart, h('button', { type: 'button', class: 'btn quiet', onclick: () => d.close() }, t('cancel')), go));
  const body = h('div', { class: 'cols' },
    !editing && h('aside', null, h('h2', null, t('add_account')), kinds, h('p', { class: 'safe' }, icon('lock'), h('span', null, t('acc_safe')))),
    form);
  const d = modal(t(editing ? 'acc_edit_title' : 'add_account'), body, { bare: true, cls: `connect${editing ? ' single' : ''}`, onclose: () => stopWaiting() });
  d.append(iconBtn('close', t('close'), () => d.close(), { class: 'shut' }));
  setKind(kind);
  (editing ? name : email).focus();
}
