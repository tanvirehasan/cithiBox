import { S, post, adopt, go } from './state.js';
import { t, setLang, getLang } from './i18n.js';
import { h, icon, iconBtn, modal, confirmBox, toast, toastError, errText, num, field, passwordInput } from './ui.js';
import { refresh } from './actions.js';
import { openAccountForm } from './accountform.js';
import { passkeySection } from './passkeys.js';
import { redraw } from './main.js';

/* ---------- settings window ---------- */

export function openSettings(tab = 'accounts') {
  const body = h('div', { class: 'pane' });
  const tabs = h('div', { class: 'tabs', role: 'tablist' });
  const d = modal(t('settings'), h('div', { class: 'settings' }, tabs, body), { cls: 'wide' });
  const show = (name) => {
    tabs.replaceChildren(...['accounts', 'general', !S.desktop && 'security'].filter(Boolean).map((n) => h('button', { type: 'button', role: 'tab', 'aria-selected': String(n === name), onclick: () => show(n) }, t(`tab_${n}`))));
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

function securityPane(d, again) {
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
  return [passkeySection(again), form, h('button', { type: 'button', class: 'btn', onclick: signOut }, icon('logout'), t('logout'))];
}

export async function signOut() {
  try { await post('logout'); } catch (e) { return toastError(e); }
  S.auth = false;
  location.reload();
}

export const langButton = () => h('button', { type: 'button', class: 'lnk', onclick: () => { setLang(getLang() === 'bn' ? 'en' : 'bn'); redraw(); } }, getLang() === 'bn' ? 'English' : 'বাংলা');
