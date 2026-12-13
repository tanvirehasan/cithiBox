// Reading a conversation.
import { S, get, post, go, account, viewRole } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, menu, avatar, num, size, shortDate, fullDate, toast, toastError, personLabel } from './ui.js';
import { act, enqueue } from './actions.js';
import { actionButtons, drawList, neighbour } from './list.js';
import { folderLabel } from './sidebar.js';
import { renderMail } from './mailview.js';
import { compose, composeMailto } from './compose.js';

let seq = 0;

export async function openThread({ keep = false } = {}) {
  const r = S.route;
  const mine = ++seq;
  const box = document.querySelector('.threadview');
  const row = S.list?.rows.find((x) => x.thread === r.thread);
  if (!keep) {
    S.thread = null;
    box.replaceChildren(bar(), h('div', { class: 'conv' }, h('h1', null, row?.subject || ''), h('p', { class: 'wait' }, h('span', { class: 'spin' }), t('loading'))));
  }
  try {
    const th = await get('thread', { id: r.thread, via: r.via });
    if (mine !== seq) return;
    const was = keep && S.thread ? new Map(S.thread.messages.map((m) => [m.id, m.open])) : null;
    const msgs = th.messages;
    const firstUnread = msgs.findIndex((m) => !m.seen && !m.draft);
    msgs.forEach((m, i) => { m.open = was?.get(m.id) ?? (i === msgs.length - 1 || m.id === r.via || (!m.seen && !m.draft)); });
    th.startAt = firstUnread > 0 ? msgs[firstUnread].id : 0;
    S.thread = th;
    draw();
    markRead(th);
    await loadBodies(msgs.filter((m) => m.open && !m.draft));
  } catch (e) {
    if (mine !== seq) return;
    toastError(e);
    if (!keep) go({ ...r, thread: 0 });
  }
}

export function closeThread() {
  seq++;
  S.thread = null;
}

function markRead(th) {
  const ids = th.messages.filter((m) => !m.seen && !m.draft).map((m) => m.id);
  if (!ids.length) return;
  const row = S.list?.rows.find((x) => x.thread === th.thread);
  if (row) { row.seen = true; drawList(); }
  enqueue(() => post('act', { op: 'read', ids })).catch(toastError);
}

async function loadBodies(msgs) {
  const need = msgs.filter((m) => !m.body);
  if (!need.length) return;
  const th = S.thread;
  try {
    const { bodies } = await get('bodies', { ids: need.map((m) => m.id).join(',') });
    for (const m of need) {
      m.body = bodies[m.id] || { error: 'message_gone' };
      if (S.thread === th) fill(m);
    }
  } catch (e) {
    if (S.thread !== th) return;
    toastError(e);
    need.forEach((m) => { m.body = { error: e.key }; fill(m); m.body = null; });
  }
}

/** The conversation as a list row, limited to the folder being viewed, so the toolbar acts on the same mail the list would. */
function asRow() {
  const row = S.list?.rows.find((x) => x.thread === S.route.thread);
  if (row) return row;
  const th = S.thread;
  if (!th) return null;
  const via = th.messages.find((m) => m.id === S.route.via);
  const same = th.messages.filter((m) => !via || m.folder === via.folder);
  return { thread: th.thread, account: th.account, ids: same.map((m) => m.id), last: same.at(-1)?.id, seen: true };
}

function bar() {
  const prev = neighbour(-1);
  const next = neighbour(1);
  const open = (r) => () => go({ ...S.route, thread: r.thread, via: r.last });
  return h('div', { class: 'toolbar' },
    iconBtn('back', t('a_back'), () => go({ ...S.route, thread: 0 })),
    actionButtons(() => [asRow()].filter(Boolean), { compact: true }),
    h('div', { class: 'pager' },
      iconBtn('prev', t('newer'), prev && open(prev), { disabled: !prev }),
      iconBtn('next', t('older'), next && open(next), { disabled: !next })));
}

function draw() {
  const th = S.thread;
  const a = account(th.account);
  const box = document.querySelector('.threadview');
  const tags = [...new Map(th.messages.filter((m) => m.role !== 'sent' && m.role !== 'drafts').map((m) => [m.folder, m])).values()];
  const last = th.messages.filter((m) => !m.draft).at(-1);
  const conv = h('div', { class: 'conv' },
    h('header', null, h('h1', null, th.subject || t('no_subject')),
      tags.map((m) => h('span', { class: 'tag' }, folderLabel({ role: m.role, name: m.folder_name }))),
      S.accounts.length > 1 && a ? h('span', { class: 'tag acct' }, h('span', { class: 'dot', style: `background:${a.color}` }), a.email) : null),
    th.messages.map((m) => {
      m.el = h('article', { class: 'msg', dataset: { id: m.id } });
      fill(m);
      return m.el;
    }),
    last && viewRole() !== 'trash' ? h('div', { class: 'answer' },
      h('button', { type: 'button', class: 'btn', onclick: () => compose({ mode: 'reply', id: last.id }) }, icon('reply'), t('reply')),
      others(last) ? h('button', { type: 'button', class: 'btn', onclick: () => compose({ mode: 'replyall', id: last.id }) }, icon('reply-all'), t('replyall')) : null,
      h('button', { type: 'button', class: 'btn', onclick: () => compose({ mode: 'forward', id: last.id }) }, icon('forward'), t('forward'))) : null);
  box.replaceChildren(bar(), conv);
  if (th.startAt) th.messages.find((m) => m.id === th.startAt)?.el.scrollIntoView({ block: 'start' });
  document.title = `${th.subject || t('no_subject')} – cithiBox`;
}

/** Is there anyone besides me and the sender? */
function others(m) {
  const me = new Set(S.accounts.map((a) => a.email));
  return [...m.to, ...m.cc].filter((p) => !me.has(p.e) && p.e !== m.from.e).length > 0;
}

function names(list, max = 3) {
  const me = new Set(S.accounts.map((a) => a.email));
  const s = list.slice(0, max).map((p) => (me.has(p.e) ? t('me') : personLabel(p))).join(', ');
  return list.length > max ? `${s} ${t('and_n', { n: num(list.length - max) })}` : s;
}

function fill(m) {
  const flip = () => { m.open = !m.open; fill(m); if (m.open) loadBodies([m]); };
  const who = m.from.me ? t('me') : personLabel(m.from);

  if (m.draft) {
    m.el.className = 'msg shut';
    m.el.replaceChildren(h('button', { type: 'button', class: 'line', onclick: () => compose({ mode: 'draft', id: m.id }) },
      avatar(m.from.n, m.from.e), h('b', { class: 'is-draft' }, t('draft')), h('span', { class: 'snip' }, m.snippet), h('time', null, shortDate(m.date))));
    return;
  }
  if (!m.open) {
    m.el.className = 'msg shut';
    m.el.replaceChildren(h('button', { type: 'button', class: 'line', 'aria-expanded': 'false', onclick: flip },
      avatar(m.from.n, m.from.e), h('b', null, who), h('span', { class: 'snip' }, m.snippet), m.attach ? h('span', { class: 'clip' }, icon('attach')) : null, h('time', { title: fullDate(m.date) }, shortDate(m.date))));
    return;
  }

  m.el.className = 'msg';
  const star = iconBtn(m.starred ? 'star-fill' : 'star', t(m.starred ? 'a_unstar' : 'a_star'), () => {
    m.starred = !m.starred;
    fill(m);
    const row = S.list?.rows.find((x) => x.thread === S.thread.thread);
    if (row) { row.starred = S.thread.messages.some((x) => x.starred); drawList(); }
    enqueue(() => post('act', { op: m.starred ? 'star' : 'unstar', ids: [m.id] })).catch(toastError);
  }, { class: `star${m.starred ? ' on' : ''}` });

  m.el.replaceChildren(
    h('div', { class: 'head' },
      avatar(m.from.n, m.from.e),
      h('div', { class: 'ids', onclick: (e) => { if (!e.target.closest('button')) flip(); } },
        h('div', null, h('b', null, m.from.n || m.from.e), m.from.n ? h('span', { class: 'addr' }, `<${m.from.e}>`) : null),
        h('button', { type: 'button', class: 'tome', 'aria-label': t('details'), onclick: (e) => details(e.currentTarget, m) }, h('span', null, t('to_x', { x: names([...m.to, ...m.cc, ...m.bcc]) || t('no_recipient') })), icon('down'))),
      h('time', { title: fullDate(m.date) }, fullDate(m.date)),
      star,
      iconBtn('reply', t('reply'), () => compose({ mode: 'reply', id: m.id })),
      iconBtn('more', t('a_more'), (e) => more(e.currentTarget, m))),
    h('div', { class: 'body' }, body(m)));
}

function body(m) {
  if (!m.body) return h('p', { class: 'wait' }, h('span', { class: 'spin' }), t('loading'));
  if (m.body.error) return h('p', { class: 'wait' }, t(`err_${m.body.error}`));
  const images = m.images || m.body.trusted || S.settings.images === 'always';
  const mail = renderMail(m.body.html, { images, onmailto: composeMailto, onkey: (e) => document.dispatchEvent(new KeyboardEvent('keydown', { key: e.key, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey })) });
  const files = m.body.files.filter((f) => !f.inline);
  return [
    mail.remote && !images ? h('div', { class: 'blocked' }, h('span', null, t('images_blocked')),
      h('button', { type: 'button', class: 'lnk', onclick: () => { m.images = true; fill(m); } }, t('images_show')),
      h('button', { type: 'button', class: 'lnk', onclick: () => { m.body.trusted = true; fill(m); post('trust', { email: m.from.e }).catch(toastError); } }, t('images_trust'))) : null,
    mail.el,
    files.length ? h('section', { class: 'files', 'aria-label': t('attachments_n', { n: num(files.length) }) },
      h('h3', null, files.length === 1 ? t('attachment_1') : t('attachments_n', { n: num(files.length) })),
      h('div', null, files.map((f) => fileCard(m, f)))) : null,
  ];
}

const CAN_VIEW = /^(image\/(jpeg|png|gif|webp|bmp)|application\/pdf|text\/plain)$/;

function fileCard(m, f) {
  const url = `api.php?a=att&id=${m.id}&part=${encodeURIComponent(f.part)}`;
  const pic = /^image\/(jpeg|png|gif|webp|bmp)$/.test(f.mime);
  const ext = (/\.([a-z0-9]{1,5})$/i.exec(f.name)?.[1] || '').toUpperCase();
  return h('div', { class: 'file' },
    h('a', { class: 'face', href: CAN_VIEW.test(f.mime) ? url : `${url}&dl=1`, target: CAN_VIEW.test(f.mime) ? '_blank' : null, rel: 'noopener', title: f.name },
      pic ? h('img', { src: url, alt: '', loading: 'lazy' }) : h('span', { class: `ext ${ext.toLowerCase()}` }, ext || icon('file')),
      h('span', { class: 'nm' }, f.name), h('small', null, size(f.size))),
    h('a', { class: 'ib', href: `${url}&dl=1`, title: t('download'), 'aria-label': `${t('download')}: ${f.name}` }, icon('download')));
}

function details(anchor, m) {
  const line = (label, v) => (v ? [h('dt', null, label), h('dd', null, v)] : null);
  const list = (x) => x.map((p) => (p.n ? `${p.n} <${p.e}>` : p.e)).join(', ');
  menu(anchor, [h('dl', { class: 'details' },
    line(t('from'), list([m.from])), line(t('to'), list(m.to)), line(t('cc'), list(m.cc)), line(t('bcc'), list(m.bcc)), line(t('date'), fullDate(m.date)), line(t('subject'), m.subject)),
  { label: t('copy_address'), onclick: () => navigator.clipboard?.writeText(m.from.e).then(() => toast(t('copied'), { ms: 2000 })) }]);
}

function more(anchor, m) {
  const one = { thread: S.thread.thread, account: S.thread.account, ids: [m.id], last: m.id };
  menu(anchor, [
    { label: t('reply'), icon: 'reply', onclick: () => compose({ mode: 'reply', id: m.id }) },
    others(m) && { label: t('replyall'), icon: 'reply-all', onclick: () => compose({ mode: 'replyall', id: m.id }) },
    { label: t('forward'), icon: 'forward', onclick: () => compose({ mode: 'forward', id: m.id }) },
    '-',
    { label: t('a_unread'), icon: 'unread', onclick: () => { act('unread', [one]); go({ ...S.route, thread: 0 }); } },
    { label: t('a_trash'), icon: 'trash', onclick: () => act('trash', [one]) },
    '-',
    { label: t('source'), icon: 'code', onclick: () => open(`api.php?a=raw&id=${m.id}`, '_blank', 'noopener') },
    { label: t('save_eml'), icon: 'download', onclick: () => { location.href = `api.php?a=raw&id=${m.id}&dl=1`; } },
  ], { align: 'right' });
}
