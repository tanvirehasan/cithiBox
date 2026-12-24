// Compose windows: recipients, editor, attachments, autosave, undoable send.
import { S, post, get, upload, account } from './state.js';
import { t } from './i18n.js';
import { h, icon, iconBtn, toast, toastError, errText, confirmBox, size, quoteDate, num } from './ui.js';
import { enqueue, refresh } from './actions.js';
import { cleanForEditor } from './mailview.js';

const MAX = 3;
const SAVE_AFTER = 2500;
const open = new Set();
const pending = new Set(); // sends still inside their undo window or on the wire

addEventListener('beforeunload', (e) => {
  if (pending.size || [...open].some((c) => c.dirty)) e.preventDefault();
});

/** {mode:'new'|'reply'|'replyall'|'forward'|'draft', id, to, subject, text} */
export async function compose(opt = {}) {
  const mode = opt.mode || 'new';
  for (const c of open) {
    if (mode !== 'new' && c.mode === mode && c.source === opt.id) return c.focus();
  }
  if (open.size >= MAX) return void toast(t('too_many'), { error: true });
  const c = new Composer(mode, opt);
  open.add(c);
  document.querySelector('.composers').append(c.el);
  layout();
  if (mode === 'new') {
    c.start({ account: S.route?.account || S.accounts[0]?.id, to: opt.to || [], cc: opt.cc || [], bcc: opt.bcc || [], subject: opt.subject || '', files: [], ref: 0, draft: 0, html: '' }, opt.text);
    return;
  }
  try {
    c.start(await post('prepare', { mode, id: opt.id }));
  } catch (e) {
    toastError(e);
    c.destroy();
  }
}

export function composeMailto(uri) {
  const [addr, qs] = uri.replace(/^mailto:/i, '').split('?');
  const q = new URLSearchParams(qs || '');
  const list = (s) => (s || '').split(',').map((x) => decodeURIComponent(x).trim()).filter(Boolean).map((e) => ({ n: '', e }));
  compose({ to: list(addr), cc: list(q.get('cc')), subject: q.get('subject') || '', text: q.get('body') || '' });
}

/** The newest windows stay open; the rest fold down when the screen is narrow. */
function layout() {
  const room = innerWidth < 900 ? 1 : Math.max(1, Math.floor((innerWidth - 40) / 580));
  const full = [...open].filter((c) => !c.small);
  full.slice(0, Math.max(0, full.length - room)).forEach((c) => c.minimize(true));
  document.body.classList.toggle('composing', open.size > 0);
}

const EMAIL = /^[^\s@<>(),;:"]+@[^\s@<>(),;:"]+\.[^\s@<>(),;:".]{2,}$/;

/** "A B <a@b.c>, d@e.f" => people */
export function parseAddresses(text) {
  return (text.match(/(?:"[^"]*"|[^,;\n"])+/g) || []).map((s) => s.trim()).filter(Boolean).flatMap((s) => {
    const m = /^(.*?)<\s*([^<>]+?)\s*>$/.exec(s);
    if (m) return [{ n: m[1].trim().replace(/^"|"$/g, ''), e: m[2].toLowerCase() }];
    const parts = s.split(/\s+/);
    return parts.length > 1 && parts.every((p) => EMAIL.test(p)) ? parts.map((e) => ({ n: '', e: e.toLowerCase() })) : [{ n: '', e: s.toLowerCase() }];
  });
}

class Recipients {
  constructor(label, onchange) {
    this.people = [];
    this.onchange = onchange;
    this.input = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', 'aria-label': label, role: 'combobox', 'aria-expanded': 'false', 'aria-autocomplete': 'list' });
    this.drop = h('ul', { class: 'suggest', role: 'listbox', hidden: true });
    this.chips = h('span', { class: 'chips' });
    this.el = h('div', { class: 'rcpt', onclick: (e) => { if (e.target === this.el || e.target === this.chips) this.input.focus(); } }, h('label', null, label), this.chips, this.drop);
    this.chips.append(this.input);
    this.input.addEventListener('input', () => this.typed());
    this.input.addEventListener('keydown', (e) => this.key(e));
    this.input.addEventListener('blur', () => setTimeout(() => { this.commit(); this.hide(); }, 120));
    this.input.addEventListener('paste', (e) => {
      const s = e.clipboardData.getData('text');
      if (/[,;\n]|@.*\s.*@/.test(s)) { e.preventDefault(); this.add(parseAddresses(s)); }
    });
  }
  set(list) { this.people = [...list]; this.draw(); }
  add(list) {
    for (const p of list) if (!this.people.some((x) => x.e === p.e)) this.people.push(p);
    this.input.value = '';
    this.hide();
    this.draw();
    this.onchange();
  }
  commit() { if (this.input.value.trim()) this.add(parseAddresses(this.input.value)); }
  draw() {
    this.chips.querySelectorAll('.chip').forEach((c) => c.remove());
    this.people.forEach((p, i) => this.input.before(h('span', { class: `chip${EMAIL.test(p.e) ? '' : ' bad'}`, title: p.e, ondblclick: () => { this.people.splice(i, 1); this.draw(); this.input.value = p.n ? `${p.n} <${p.e}>` : p.e; this.input.focus(); } },
      h('span', null, p.n || p.e), iconBtn('close', `${t('remove')}: ${p.e}`, () => { this.people.splice(i, 1); this.draw(); this.onchange(); }, { tabindex: -1 }))));
  }
  hide() { this.drop.hidden = true; this.at = -1; this.input.setAttribute('aria-expanded', 'false'); }
  typed() {
    clearTimeout(this.timer);
    const q = this.input.value.trim();
    if (/[,;]$/.test(this.input.value)) return this.commit();
    if (!q) return this.hide();
    this.timer = setTimeout(async () => {
      const { contacts } = await get('contacts', { q }).catch(() => ({ contacts: [] }));
      if (this.input.value.trim() !== q || document.activeElement !== this.input) return;
      const list = contacts.filter((c) => !this.people.some((p) => p.e === c.e));
      if (!list.length) return this.hide();
      this.drop.replaceChildren(...list.map((c) => h('li', { role: 'option', onpointerdown: (e) => { e.preventDefault(); this.add([c]); this.input.focus(); } }, h('b', null, c.n || c.e), c.n ? h('span', null, c.e) : null)));
      this.list = list;
      this.drop.hidden = false;
      this.input.setAttribute('aria-expanded', 'true');
      this.mark(0);
    }, 140);
  }
  mark(i) {
    this.at = i;
    [...this.drop.children].forEach((li, k) => { li.classList.toggle('on', k === i); li.setAttribute('aria-selected', String(k === i)); });
  }
  key(e) {
    const up = !this.drop.hidden;
    if (up && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
      e.preventDefault();
      this.mark((this.at + (e.key === 'ArrowDown' ? 1 : -1) + this.list.length) % this.list.length);
    } else if (['Enter', 'Tab', ','].includes(e.key) && this.input.value.trim() && !e.ctrlKey && !e.metaKey) {
      e.preventDefault();
      up ? this.add([this.list[this.at]]) : this.commit();
    } else if (e.key === 'Escape' && up) {
      e.stopPropagation();
      this.hide();
    } else if (e.key === 'Backspace' && !this.input.value && this.people.length) {
      this.people.pop();
      this.draw();
      this.onchange();
    }
  }
}

class Composer {
  constructor(mode, opt) {
    this.mode = mode;
    this.source = opt.id;
    this.files = [];
    this.dirty = false;
    this.ready = false;
    this.draft = 0;
    this.saving = Promise.resolve();
    const changed = () => this.touch();

    this.titleEl = h('span', { class: 'ttl' }, t('new_message'));
    this.status = h('span', { class: 'st', role: 'status' });
    this.from = h('select', { 'aria-label': t('from'), onchange: () => { this.swapSignature(); changed(); } }, S.accounts.map((a) => h('option', { value: a.id }, a.name ? `${a.name} <${a.email}>` : a.email)));
    this.to = new Recipients(t('to'), changed);
    this.cc = new Recipients(t('cc'), changed);
    this.bcc = new Recipients(t('bcc'), changed);
    this.ccBtn = h('button', { type: 'button', class: 'lnk', onclick: () => { this.showCc(true); this.cc.input.focus(); } }, 'Cc');
    this.bccBtn = h('button', { type: 'button', class: 'lnk', onclick: () => { this.showBcc(true); this.bcc.input.focus(); } }, 'Bcc');
    this.to.el.append(h('span', { class: 'ccs' }, this.ccBtn, this.bccBtn));
    this.subject = h('input', { type: 'text', class: 'subj', placeholder: t('subject'), 'aria-label': t('subject'), oninput: () => { this.titleEl.textContent = this.subject.value || t('new_message'); changed(); } });
    this.editor = h('div', { class: 'editor', contenteditable: 'true', role: 'textbox', 'aria-multiline': 'true', 'aria-label': t('body_label'), oninput: changed, onpaste: (e) => this.paste(e), onclick: (e) => this.blankClick(e) });
    this.list = h('div', { class: 'atts' });
    this.pick = h('input', { type: 'file', multiple: true, hidden: true, onchange: () => { this.attach([...this.pick.files]); this.pick.value = ''; } });
    this.pickImg = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp', hidden: true, onchange: () => { this.addImage(this.pickImg.files[0]); this.pickImg.value = ''; } });

    const cmd = (c, v) => () => { this.editor.focus(); document.execCommand(c, false, v); this.touch(); };
    const keep = { onpointerdown: (e) => e.preventDefault() }; // do not lose the selection
    this.format = h('div', { class: 'format', role: 'toolbar', 'aria-label': t('formatting'), hidden: innerWidth < 900 },
      iconBtn('bold', t('bold'), cmd('bold'), keep), iconBtn('italic', t('italic'), cmd('italic'), keep), iconBtn('underline', t('underline'), cmd('underline'), keep), h('span', { class: 'sep' }),
      iconBtn('bullets', t('bullets'), cmd('insertUnorderedList'), keep), iconBtn('numbers', t('numbers'), cmd('insertOrderedList'), keep), iconBtn('quote', t('quote'), cmd('formatBlock', 'blockquote'), keep),
      iconBtn('clear', t('clear_format'), () => { cmd('removeFormat')(); cmd('formatBlock', 'div')(); }, keep));
    this.sendBtn = h('button', { type: 'button', class: 'btn primary send', title: 'Ctrl+Enter', onclick: () => this.send() }, t('send'));
    this.sizeBtn = iconBtn('full', t('fullscreen'), () => this.toggleFull());

    this.el = h('section', { class: 'composer wait', role: 'dialog', 'aria-label': t('new_message') },
      h('header', { onclick: (e) => { if (!e.target.closest('button')) this.minimize(!this.small); } }, this.titleEl, this.status,
        iconBtn('minimize', t('minimize'), () => this.minimize(!this.small)), this.sizeBtn, iconBtn('close', t('save_close'), () => this.close())),
      h('div', { class: 'fields' },
        h('div', { class: 'rcpt from', hidden: S.accounts.length < 2 }, h('label', null, t('from')), this.from),
        this.to.el, this.cc.el, this.bcc.el, this.subject),
      this.editor, this.list, this.format,
      h('footer', null, this.sendBtn,
        iconBtn('format', t('formatting'), () => { this.format.hidden = !this.format.hidden; }),
        iconBtn('attach', t('attach'), () => this.pick.click()),
        iconBtn('link', t('insert_link'), () => this.link(), keep),
        iconBtn('image', t('insert_image'), () => this.pickImg.click()),
        h('span', { class: 'grow' }),
        iconBtn('trash', t('discard'), () => this.discard())),
      h('div', { class: 'dropzone' }, t('drop_here')), this.pick, this.pickImg);
    this.showCc(false);
    this.showBcc(false);

    this.el.addEventListener('keydown', (e) => {
      e.stopPropagation();
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); this.to.commit(); this.cc.commit(); this.bcc.commit(); this.send(); }
      if (e.key === 'Escape') this.close();
    });
    let depth = 0;
    const hasFiles = (e) => e.dataTransfer?.types.includes('Files');
    this.el.addEventListener('dragenter', (e) => { if (hasFiles(e)) { depth++; this.el.classList.add('dropping'); } });
    this.el.addEventListener('dragleave', () => { if (--depth <= 0) { depth = 0; this.el.classList.remove('dropping'); } });
    this.el.addEventListener('dragover', (e) => { if (hasFiles(e)) e.preventDefault(); });
    this.el.addEventListener('drop', (e) => { if (!hasFiles(e)) return; e.preventDefault(); depth = 0; this.el.classList.remove('dropping'); this.attach([...e.dataTransfer.files]); });
  }

  start(d, text) {
    this.ref = d.ref;
    this.draft = d.draft;
    this.from.value = String(d.account);
    this.to.set(d.to);
    this.cc.set(d.cc);
    this.bcc.set(d.bcc);
    if (d.cc.length) this.showCc(true);
    if (d.bcc.length) this.showBcc(true);
    this.subject.value = d.subject;
    this.titleEl.textContent = d.subject || t('new_message');
    this.files = d.files.map((f) => ({ ...f, done: true }));
    this.drawFiles();

    if (this.mode === 'draft') {
      this.editor.innerHTML = cleanForEditor(d.html);
    } else {
      this.editor.append(h('div', null, text ? text.split(/\r?\n/).flatMap((l, i) => (i ? [h('br'), l] : [l])) : h('br')));
      this.editor.append(this.signature());
      if (d.orig) this.editor.append(h('div', null, h('br')), this.quote(d));
    }
    this.el.classList.remove('wait');
    this.ready = true;
    this.dirty = false;
    if (this.mode === 'new' || this.mode === 'forward') (this.to.people.length ? this.subject.value ? this.editor : this.subject : this.to.input).focus();
    else this.focus();
  }

  focus() {
    this.minimize(false);
    this.editor.focus();
    getSelection().setPosition(this.editor.firstChild || this.editor, 0);
    this.editor.scrollTop = 0;
  }
  /** Clicking the empty space of an unwritten message should start it, not continue the signature. */
  blankClick(e) {
    const top = this.editor.firstElementChild;
    if (e.target === this.editor && top && !top.textContent.trim() && getSelection().isCollapsed) getSelection().setPosition(top, 0);
  }

  /** Attribution stays in English: it is for the recipient's mail program as much as for the recipient. */
  quote(d) {
    const o = d.orig;
    const name = (p) => (p.n ? `${p.n} <${p.e}>` : p.e);
    const inner = cleanForEditor(d.html);
    if (this.mode === 'forward') {
      const box = h('div', { class: 'gmail_quote' }, h('div', { class: 'gmail_attr' },
        '---------- Forwarded message ---------', h('br'), `From: ${name(o.from)}`, h('br'), `Date: ${quoteDate(o.date)}`, h('br'), `Subject: ${o.subject}`, h('br'), `To: ${o.to.map(name).join(', ')}`,
        o.cc.length ? [h('br'), `Cc: ${o.cc.map(name).join(', ')}`] : null), h('br'));
      box.insertAdjacentHTML('beforeend', inner);
      return box;
    }
    return h('div', { class: 'gmail_quote' }, h('div', { class: 'gmail_attr' }, `On ${quoteDate(o.date)}, ${name(o.from)} wrote:`),
      h('blockquote', { class: 'gmail_quote', style: 'margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex', innerHTML: inner }));
  }

  signature() {
    const s = account(this.from.value)?.signature?.trim();
    return h('div', { class: 'cb-sig', innerHTML: s ? `<br>${cleanForEditor(s)}` : '' });
  }
  swapSignature() { this.editor.querySelector('.cb-sig')?.replaceWith(this.signature()); }

  showCc(on) { this.cc.el.hidden = !on; this.ccBtn.hidden = on; }
  showBcc(on) { this.bcc.el.hidden = !on; this.bccBtn.hidden = on; }

  minimize(on) {
    this.small = on;
    this.el.classList.toggle('small', on);
    if (!on) layout();
  }
  toggleFull() {
    const on = this.el.classList.toggle('fullsize');
    this.small = false;
    this.el.classList.remove('small');
    this.sizeBtn.replaceChildren(icon(on ? 'unfull' : 'full'));
    this.sizeBtn.title = t(on ? 'unfullscreen' : 'fullscreen');
  }

  /* ---------- content ---------- */

  paste(e) {
    const img = [...e.clipboardData.files].find((f) => /^image\/(png|jpeg|gif|webp)$/.test(f.type));
    const html = e.clipboardData.getData('text/html');
    if (img && !html) {
      e.preventDefault();
      this.addImage(img);
    } else if (html) {
      e.preventDefault();
      document.execCommand('insertHTML', false, cleanForEditor(html));
    }
  }

  async addImage(file) {
    if (!file) return;
    const at = getSelection().rangeCount && this.editor.contains(getSelection().anchorNode) ? getSelection().getRangeAt(0) : null;
    this.setStatus(t('loading'));
    try {
      const u = await upload(file);
      this.setStatus('');
      const im = h('img', { src: `api.php?a=upl&t=${u.token}`, alt: u.name, style: 'max-width:100%' });
      at ? at.insertNode(im) : this.editor.prepend(im);
      at?.collapse(false);
      this.touch();
    } catch (e) { this.setStatus(''); toastError(e); }
  }

  link() {
    const sel = getSelection();
    const range = sel.rangeCount && this.editor.contains(sel.anchorNode) ? sel.getRangeAt(0).cloneRange() : null;
    let url = prompt(t('link_prompt'), 'https://');
    if (!url || url === 'https://') return;
    if (!/^(https?:|mailto:)/i.test(url)) url = `https://${url}`;
    this.editor.focus();
    if (range) { sel.removeAllRanges(); sel.addRange(range); }
    if (!range || range.collapsed) {
      const a = h('a', { href: url }, url);
      document.execCommand('insertHTML', false, a.outerHTML + '&nbsp;');
    } else document.execCommand('createLink', false, url);
    this.touch();
  }

  attach(files) {
    for (const f of files) {
      if (f.size > S.maxMb * 1048576) { toast(t('err_file_too_big', { d: num(S.maxMb) }), { error: true }); continue; }
      const item = { name: f.name, size: f.size, pct: 0 };
      this.files.push(item);
      upload(f, (p) => { item.pct = p; if (item.bar) item.bar.style.width = `${p * 100}%`; }).then((u) => {
        Object.assign(item, u, { done: true });
        this.drawFiles();
        this.touch();
      }, (e) => {
        this.files = this.files.filter((x) => x !== item);
        this.drawFiles();
        toastError(e);
      });
    }
    this.drawFiles();
  }

  drawFiles() {
    this.list.replaceChildren(...this.files.map((f) => h('div', { class: 'att' },
      h('span', { class: 'nm', title: f.name }, f.name), h('small', null, size(f.size)),
      f.done ? iconBtn('close', `${t('remove')}: ${f.name}`, () => { this.files = this.files.filter((x) => x !== f); this.drawFiles(); this.touch(); }) : h('span', { class: 'bar' }, f.bar = h('i', { style: `width:${f.pct * 100}%` })))));
  }

  /* ---------- saving and sending ---------- */

  data() {
    // Copied into an inert document: a picture whose address is set in the live page would be fetched at once.
    const body = document.implementation.createHTMLDocument('').importNode(this.editor, true);
    for (const i of body.querySelectorAll('img[data-cb-src]')) {
      i.setAttribute('src', i.getAttribute('data-cb-src'));
      i.removeAttribute('data-cb-src');
    }
    return {
      account: +this.from.value,
      to: this.to.people, cc: this.cc.people, bcc: this.bcc.people,
      subject: this.subject.value,
      html: body.textContent.trim() || body.querySelector('img') ? body.innerHTML : '',
      files: this.files.filter((f) => f.done).map((f) => f.token),
      ref: this.ref || 0, forward: this.mode === 'forward', draft: this.draft,
    };
  }

  setStatus(s) { this.status.textContent = s; }

  touch() {
    if (!this.ready) return;
    this.dirty = true;
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.save(), SAVE_AFTER);
  }

  /** Saves run strictly one after another; each needs the id the previous one returned. */
  save() {
    clearTimeout(this.timer);
    this.saving = this.saving.then(async () => {
      if (!this.dirty) return;
      this.dirty = false;
      this.setStatus(t('saving'));
      try {
        this.draft = (await enqueue(() => post('draft', this.data()))).draft;
        this.setStatus(t('saved'));
      } catch (e) {
        this.dirty = true;
        this.setStatus(t('save_failed'));
        this.saveError = e;
      }
    });
    return this.saving;
  }

  async close() {
    [this.to, this.cc, this.bcc].forEach((r) => r.commit());
    if (this.dirty) {
      this.el.classList.add('wait');
      await this.save();
      this.el.classList.remove('wait');
      if (this.dirty) return void toastError(this.saveError);
    }
    this.destroy();
  }

  async discard() {
    const id = () => this.draft;
    clearTimeout(this.timer);
    this.dirty = false;
    this.el.hidden = true;
    await this.saving;
    this.destroy();
    if (id()) enqueue(() => post('discard', { id: id() })).catch(toastError);
    toast(t('discarded'), { ms: 3000 });
  }

  destroy() {
    clearTimeout(this.timer);
    open.delete(this);
    this.el.remove();
    layout();
  }

  async send() {
    [this.to, this.cc, this.bcc].forEach((r) => r.commit());
    const all = [...this.to.people, ...this.cc.people, ...this.bcc.people];
    if (!all.length) { toast(t('err_no_recipients'), { error: true }); this.to.input.focus(); return; }
    const bad = all.find((p) => !EMAIL.test(p.e));
    if (bad) return void toast(t('err_address_invalid', { d: bad.e }), { error: true });
    if (this.files.some((f) => !f.done)) return void toast(t('wait_upload'), { error: true });
    if (!this.subject.value.trim() && !(await confirmBox(t('no_subject_q'), '', t('send_anyway'), { danger: false }))) return void this.subject.focus();
    if (!this.files.length && this.mode !== 'forward' && this.mentionsAttachment() && !(await confirmBox(t('no_attach_q'), t('no_attach_text'), t('send_anyway'), { danger: false }))) return;

    clearTimeout(this.timer);
    this.el.hidden = true;
    open.delete(this);
    layout();
    pending.add(this);
    const bring = () => {
      pending.delete(this);
      open.add(this);
      this.el.hidden = false;
      this.minimize(false);
      this.dirty = true;
    };
    const wait = S.settings.undo_seconds;
    if (wait) {
      const undone = await new Promise((done) => {
        const shut = toast(t('sending'), { action: t('undo'), onaction: () => { clearTimeout(timer); done(true); }, ms: 0 });
        const timer = setTimeout(() => { shut(); done(false); }, wait * 1000);
      });
      if (undone) { bring(); this.touch(); return; }
    }
    const shut = toast(t('sending'), { ms: 0 });
    try {
      await this.saving;
      const r = await post('send', this.data());
      pending.delete(this);
      this.el.remove();
      shut();
      r.warning ? toast(t('sent_nocopy'), { ms: 9000 }) : toast(t('sent_ok'), { ms: 3000 });
      refresh();
    } catch (e) {
      shut();
      bring();
      toast(errText(e), { error: true, ms: 12000 });
    }
  }

  mentionsAttachment() {
    const c = this.editor.cloneNode(true);
    c.querySelectorAll('.gmail_quote, .cb-sig').forEach((n) => n.remove());
    return /\b(attached|attachment|enclosed)\b|সংযুক্ত|অ্যাটাচ|এটাচ/i.test(c.textContent);
  }
}

addEventListener('resize', layout);
