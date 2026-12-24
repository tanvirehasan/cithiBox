// Signing in with a fingerprint, a face or a device PIN. The server side is src/Passkeys.php.
import { S, post, adopt } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, modal, confirmBox, toast, toastError, errText, field, fullDate, passwordInput } from './ui.js';

const enc = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const dec = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));

/** Browsers offer passkeys on HTTPS (or localhost) and only at a name, not at a bare IP address. */
export const canUsePasskeys = () => isSecureContext && 'PublicKeyCredential' in window && !/^[\d.]+$|^\[/.test(location.hostname);

/** The browser's own errors, as ours. */
async function ask(fn) {
  try {
    return await fn();
  } catch (e) {
    const key = { NotAllowedError: 'passkey_cancelled', AbortError: 'passkey_cancelled', InvalidStateError: 'passkey_exists', NotSupportedError: 'passkey_device', ConstraintError: 'passkey_device', SecurityError: 'passkey_address' }[e.name];
    throw key ? Object.assign(new Error(key), { key }) : e;
  }
}

export async function passkeySignIn() {
  const o = await post('passkey_login_start');
  const c = await ask(() => navigator.credentials.get({ publicKey: { challenge: dec(o.challenge), userVerification: 'required', timeout: 120000 } }));
  adopt(await post('passkey_login', { id: enc(c.rawId), client: enc(c.response.clientDataJSON), data: enc(c.response.authenticatorData), sig: enc(c.response.signature) }));
}

async function create(name, password) {
  const o = await post('passkey_add_start', { password });
  const c = await ask(() => navigator.credentials.create({
    publicKey: {
      challenge: dec(o.challenge),
      rp: { name: 'cithiBox' },
      user: { id: dec(o.user), name: 'cithiBox', displayName: 'cithiBox' },
      pubKeyCredParams: o.algs.map((alg) => ({ type: 'public-key', alg })),
      excludeCredentials: o.known.map((id) => ({ type: 'public-key', id: dec(id) })),
      authenticatorSelection: { residentKey: 'required', requireResidentKey: true, userVerification: 'required' },
      attestation: 'none',
      timeout: 120000,
    },
  }));
  const r = c.response;
  const key = r.getPublicKey?.();
  if (!key) throw Object.assign(new Error('passkey_device'), { key: 'passkey_device' });
  adopt(await post('passkey_add', { name, id: enc(c.rawId), client: enc(r.clientDataJSON), data: enc(r.getAuthenticatorData()), key: enc(key), alg: r.getPublicKeyAlgorithm() }));
}

/** A name to start from, such as "Chrome on Windows". */
function deviceName() {
  const ua = navigator.userAgent;
  const find = (list) => list.find(([re]) => re.test(ua))?.[1];
  const os = find([[/iPhone/, 'iPhone'], [/iPad/, 'iPad'], [/Android/, 'Android'], [/Windows/, 'Windows'], [/Mac OS/, 'Mac'], [/CrOS/, 'Chromebook'], [/Linux/, 'Linux']]);
  const app = find([[/Edg/, 'Edge'], [/OPR/, 'Opera'], [/Firefox|FxiOS/, 'Firefox'], [/Chrome|CriOS/, 'Chrome'], [/Safari/, 'Safari']]);
  return [app, os].filter(Boolean).join(' on ');
}

function addForm(again) {
  const name = h('input', { value: deviceName(), maxlength: 60, required: true, autocomplete: 'off' });
  const pw = passwordInput({ autocomplete: 'current-password' });
  const err = h('p', { class: 'formerr', role: 'alert', hidden: true });
  const save = h('button', { class: 'btn primary' }, t('pk_continue'));
  const d = modal(t('pk_add'), h('form', {
    class: 'pkform',
    onsubmit: async (e) => {
      e.preventDefault();
      save.disabled = true;
      err.hidden = true;
      try {
        await create(name.value, pw.input.value);
        d.close();
        toast(t('pk_added'));
        again();
      } catch (x) {
        if (!x.key) console.error(x);
        err.textContent = errText(x);
        err.hidden = false;
        save.disabled = false;
      }
    },
  }, h('p', { class: 'note' }, t('pk_add_text')), field(t('pk_name'), name), field(t('password_old'), pw), err,
  h('div', { class: 'btns' }, h('button', { type: 'button', class: 'btn', onclick: () => d.close() }, t('cancel')), save)), { cls: 'small' });
  pw.input.focus();
}

/** The passkey part of Settings → Security. */
export function passkeySection(again) {
  const remove = async (k) => {
    if (!(await confirmBox(t('pk_remove_q', { n: k.name }), t('pk_remove_text'), t('pk_remove')))) return;
    try {
      adopt(await post('passkey_delete', { id: k.id }));
      toast(t('pk_removed'));
      again();
    } catch (e) { toastError(e); }
  };
  return h('section', { class: 'passkeys' }, h('h3', null, t('passkeys')), h('p', { class: 'note' }, t('pk_text')),
    S.passkeys.length > 0 && h('ul', { class: 'acclist' }, S.passkeys.map((k) => h('li', null, icon('passkey'),
      h('div', null, h('b', null, k.name), h('small', null, [k.host, k.used ? t('pk_used', { d: fullDate(k.used) }) : t('pk_unused')].join(' · '))),
      iconBtn('trash', t('pk_remove'), () => remove(k))))),
    canUsePasskeys() ? h('button', { type: 'button', class: 'btn', onclick: () => addForm(again) }, icon('add'), t('pk_add')) : h('p', { class: 'note' }, t('pk_cannot')));
}
