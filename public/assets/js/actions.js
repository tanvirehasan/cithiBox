// Archive, delete, star... Shown at once, sent to the server in order, undoable.
import { S, post, get, go, viewRole, account } from './state.js';
import { t } from './i18n.js';
import { toast, toastError, confirmBox, num } from './ui.js';
import { drawList, loadList } from './list.js';
import { drawSidebar } from './sidebar.js';

let queue = Promise.resolve();
let waiting = 0;
export const busy = () => waiting > 0;

/** Server work runs one at a time, so an undo can never overtake what it undoes. */
export function enqueue(fn) {
  waiting++;
  const p = queue.then(fn, fn);
  queue = p.catch(() => {}).then(() => { if (--waiting === 0) refresh(); });
  return p;
}

export async function refresh() {
  try {
    const { accounts } = await get('state');
    S.accounts = accounts;
    drawSidebar();
    if (!waiting) await loadList({ quiet: true });
  } catch (e) {
    toastError(e);
  }
}

const FLAG = { read: ['seen', true], unread: ['seen', false], star: ['starred', true], unstar: ['starred', false] };
/** Views that keep showing a message after it was archived or filed. */
const SPANNING = new Set(['all', 'starred', 'unread', 'search']);

/** rows: list rows, or {thread, ids} built from an open conversation */
export async function act(op, rows, { folder } = {}) {
  if (!rows.length) return;
  const ids = rows.flatMap((r) => (op === 'star' && r.last ? [r.last] : r.ids));
  const touched = new Set(rows.map((r) => r.thread));

  if (op === 'delete' && !(await confirmBox(t('delete_q', { n: num(rows.length) }), t('empty_text'), t('a_delete')))) return;

  if (FLAG[op]) {
    const [k, v] = FLAG[op];
    S.list?.rows.forEach((r) => { if (touched.has(r.thread)) r[k] = v; });
    S.sel.clear();
    drawList();
    enqueue(() => post('act', { op, ids })).catch(toastError);
    return;
  }

  if (S.list && !(SPANNING.has(viewRole()) && ['archive', 'inbox', 'move'].includes(op))) {
    const before = S.list.rows.length;
    S.list.rows = S.list.rows.filter((r) => !touched.has(r.thread));
    S.list.total -= before - S.list.rows.length;
  }
  S.sel.clear();
  if (S.route.thread) go({ ...S.route, thread: 0 });
  drawList();

  const job = enqueue(() => post('act', { op, ids, folder: folder?.id }));
  toast(t(`done_${op}`, { n: num(rows.length), f: folder?.name }), op === 'delete' ? {} : {
    action: t('undo'),
    onaction: async () => {
      try {
        const { undo } = await job;
        if (undo.length) await enqueue(() => post('act', { op: 'restore', undo }));
        toast(t('undone'), { ms: 2500 });
      } catch (e) { toastError(e); }
    },
  });
  job.catch(toastError);
}

/** Folders a selection can be filed into: only within one account. */
export function moveTargets(rows) {
  const ids = new Set(rows.map((r) => r.account));
  if (ids.size !== 1) return null;
  const a = account([...ids][0]);
  return (a?.folders || []).filter((f) => !['drafts', 'sent'].includes(f.role) && f.id !== S.route.folder);
}
