<?php
declare(strict_types=1);

namespace CithiBox;

use Horde_Imap_Client_Socket as Socket;

/** Lists, searches and acts on mail. Reads come from MySQL, writes go to the server first. */
final class Messages
{
    private const HIDDEN = "'trash','junk'";

    /** Accounts, folders and unread counts for the sidebar. */
    public static function state(): array
    {
        $unread = $drafts = [];
        foreach (Db::all('SELECT folder_id f, COUNT(DISTINCT thread_id) n FROM messages WHERE seen=0 GROUP BY folder_id') as $r) {
            $unread[$r['f']] = (int) $r['n'];
        }
        foreach (Db::all("SELECT m.folder_id f, COUNT(*) n FROM messages m JOIN folders d ON d.id=m.folder_id WHERE d.role='drafts' GROUP BY m.folder_id") as $r) {
            $drafts[$r['f']] = (int) $r['n'];
        }
        $folders = [];
        foreach (Db::all('SELECT id, account_id, name, role, total, pending FROM folders WHERE selectable=1 ORDER BY name') as $f) {
            $f['unread'] = $unread[$f['id']] ?? 0;
            if ($f['role'] === 'drafts') {
                $f['drafts'] = $drafts[$f['id']] ?? 0;
            }
            $folders[$f['account_id']][] = $f;
        }
        return array_map(function ($a) use ($folders) {
            $a = Accounts::publicView($a);
            $a['folders'] = $folders[$a['id']] ?? [];
            return $a;
        }, Accounts::all());
    }

    /**
     * One page of conversations.
     * $p: view (inbox|starred|sent|drafts|archive|junk|trash|all|unread|folder|search), account, folder, q, page
     */
    public static function list(array $p): array
    {
        $size = Settings::user()['page_size'];
        $page = max(1, (int) ($p['page'] ?? 1));
        $view = (string) ($p['view'] ?? 'inbox');
        $acct = (int) ($p['account'] ?? 0);
        $join = '';
        $where = [];
        $args = [];
        $scope = fn(string $cond) => "m.folder_id IN (SELECT id FROM folders WHERE $cond" . ($acct ? " AND account_id=$acct" : '') . ')';
        $everywhere = $scope("COALESCE(role,'') NOT IN (" . self::HIDDEN . ')');
        $byMessage = false;

        switch ($view) {
            case 'starred':
                $where[] = "m.flagged=1 AND $everywhere";
                break;
            case 'unread':
                $where[] = "m.seen=0 AND $everywhere";
                break;
            case 'all':
                $where[] = $scope("COALESCE(role,'') NOT IN (" . self::HIDDEN . ",'drafts')");
                break;
            case 'folder':
                $where[] = 'm.folder_id=?';
                $args[] = (int) ($p['folder'] ?? 0);
                $byMessage = Db::val('SELECT role FROM folders WHERE id=?', [(int) ($p['folder'] ?? 0)]) === 'drafts';
                break;
            case 'search':
                [$w, $args, $join] = self::parseSearch((string) ($p['q'] ?? ''), $scope, $everywhere);
                $where = $w;
                break;
            case 'inbox': case 'sent': case 'drafts': case 'archive': case 'junk': case 'trash':
                $where[] = $scope("role='$view'");
                $byMessage = $view === 'drafts';
                break;
            default:
                throw new AppError('bad_request', $view, 400);
        }

        $key = $byMessage ? 'm.id' : 'm.thread_id';
        $w = implode(' AND ', $where);
        $total = (int) Db::val("SELECT COUNT(DISTINCT $key) FROM messages m $join WHERE $w", $args);
        $page = min($page, max(1, (int) ceil($total / $size)));
        $groups = Db::all(
            "SELECT $key g, MAX(m.date_ts) d, GROUP_CONCAT(m.id ORDER BY m.date_ts, m.id) ids
             FROM messages m $join WHERE $w GROUP BY $key ORDER BY d DESC, g DESC LIMIT $size OFFSET " . ($page - 1) * $size,
            $args
        );
        return ['rows' => self::rows($groups, $view, $byMessage), 'total' => $total, 'page' => $page, 'size' => $size];
    }

    private static function rows(array $groups, string $view, bool $byMessage): array
    {
        if (!$groups) {
            return [];
        }
        $inView = [];
        foreach ($groups as $g) {
            $inView[$g['g']] = array_map('intval', explode(',', $g['ids']));
        }
        $cols = 'm.id,m.account_id,m.folder_id,m.thread_id,m.mid_hash,m.subject,m.from_name,m.from_email,m.addr_json,m.date_ts,m.seen,m.flagged,m.answered,m.draft,m.has_attach,m.snippet,f.role,f.name folder';
        $keys = array_keys($inView);
        $col = $byMessage ? 'm.id' : 'm.thread_id';
        $byKey = [];
        foreach (Db::all("SELECT $cols FROM messages m JOIN folders f ON f.id=m.folder_id WHERE $col IN (" . Db::marks($keys) . ') ORDER BY m.date_ts, m.id', $keys) as $m) {
            $byKey[$byMessage ? $m['id'] : $m['thread_id']][] = $m;
        }
        $own = self::own();
        $out = [];
        foreach ($inView as $k => $ids) {
            $hit = array_fill_keys($ids, true);
            $all = $byKey[$k] ?? [];
            $mine = array_values(array_filter($all, fn($m) => isset($hit[$m['id']])));
            if (!$mine) {
                continue;
            }
            $last = end($mine);
            // The conversation as it will open: without binned or junk copies, unless that is what we are looking at.
            $hiddenView = in_array($last['role'], ['trash', 'junk'], true);
            $conv = [];
            foreach ($all as $m) {
                if (in_array($m['role'], ['trash', 'junk'], true) === $hiddenView) {
                    $conv[$m['mid_hash']] ??= $m;
                }
            }
            $people = [];
            $toView = in_array($view, ['sent', 'drafts'], true) || in_array($last['role'], ['sent', 'drafts'], true);
            if ($toView && count($conv) < 2) {
                foreach (json_decode($last['addr_json'], true)['to'] as $a) {
                    $people[$a['e']] = ['n' => self::shortName($a['n'], $a['e']), 'me' => isset($own[$a['e']]), 'u' => false];
                }
            } else {
                $toView = false;
                foreach ($conv as $m) {
                    $e = $m['draft'] ? '#draft' : $m['from_email'];
                    $me = isset($own[$m['from_email']]);
                    $people[$me && !$m['draft'] ? '#me' : $e] ??= ['n' => self::shortName($m['from_name'], $m['from_email']), 'me' => $me, 'u' => false, 'draft' => (bool) $m['draft']];
                    if (!$m['seen']) {
                        $people[$me && !$m['draft'] ? '#me' : $e]['u'] = true;
                    }
                }
            }
            $first = reset($conv) ?: $last;
            $labels = [];
            foreach ($mine as $m) {
                $labels[$m['folder_id']] = ['role' => $m['role'], 'name' => $m['folder']];
            }
            $out[] = [
                'thread' => (int) $last['thread_id'],
                'account' => (int) $last['account_id'],
                'ids' => $ids,
                'last' => (int) $last['id'],
                'draft' => $last['role'] === 'drafts',
                'count' => count($conv),
                'people' => array_values($people),
                'to' => $toView,
                'subject' => count($conv) > 1 ? preg_replace('/^((re|fwd?)\s*:\s*)+/iu', '', $first['subject']) : $last['subject'],
                'snippet' => $last['snippet'],
                'date' => (int) $last['date_ts'],
                'seen' => !array_filter($mine, fn($m) => !$m['seen']),
                'starred' => (bool) array_filter($mine, fn($m) => $m['flagged']),
                'answered' => (bool) $last['answered'],
                'attach' => (bool) array_filter($conv, fn($m) => $m['has_attach']),
                'labels' => array_values($labels),
            ];
        }
        return $out;
    }

    private static function shortName(string $name, string $email): string
    {
        return $name !== '' ? $name : (strstr($email, '@', true) ?: $email);
    }

    private static function own(): array
    {
        return array_fill_keys(Db::col('SELECT email FROM accounts'), true);
    }

    /** from: to: subject: has:attachment is:unread|read|starred in:inbox|sent|trash|spam|... before: after: plus free words and "phrases" */
    private static function parseSearch(string $q, callable $scope, string $everywhere): array
    {
        preg_match_all('/(?:([a-z]+):)?(?:"([^"]*)"|(\S+))/iu', trim($q), $tokens, PREG_SET_ORDER);
        $where = [];
        $args = [];
        $join = '';
        $in = $everywhere;
        $like = fn(string $s) => '%' . addcslashes($s, '%_\\') . '%';
        foreach (array_slice($tokens, 0, 12) as $t) {
            $op = strtolower($t[1] ?? '');
            $v = ($t[3] ?? '') !== '' ? $t[3] : $t[2];
            if ($v === '') {
                continue;
            }
            $lv = strtolower($v);
            switch ($op) {
                case 'from':
                    $where[] = '(m.from_email LIKE ? OR m.from_name LIKE ?)';
                    array_push($args, $like($v), $like($v));
                    break;
                case 'to':
                    $where[] = 'm.addr_json LIKE ?';
                    $args[] = $like($v);
                    break;
                case 'subject':
                    $where[] = 'm.subject LIKE ?';
                    $args[] = $like($v);
                    break;
                case 'has':
                    $where[] = 'm.has_attach=1';
                    break;
                case 'is':
                    $where[] = ['unread' => 'm.seen=0', 'read' => 'm.seen=1', 'starred' => 'm.flagged=1'][$lv] ?? '1=1';
                    break;
                case 'in':
                    $role = ['spam' => 'junk', 'bin' => 'trash'][$lv] ?? $lv;
                    $in = in_array($role, ['inbox', 'sent', 'drafts', 'archive', 'junk', 'trash'], true) ? $scope("role='$role'") : $scope('1=1');
                    break;
                case 'before':
                case 'after':
                    if (($ts = strtotime(str_replace('/', '-', $v))) !== false) {
                        $where[] = 'm.date_ts ' . ($op === 'before' ? '<' : '>=') . ' ?';
                        $args[] = $ts;
                    }
                    break;
                default:
                    if ($op !== '') {
                        $v = "$op:$v"; // "10:30" and the like are ordinary text
                    }
                    $join = 'LEFT JOIN message_text x ON x.message_id=m.id';
                    $where[] = '(m.subject LIKE ? OR m.from_name LIKE ? OR m.from_email LIKE ? OR m.addr_json LIKE ? OR x.body LIKE ?)';
                    array_push($args, ...array_fill(0, 5, $like($v)));
            }
        }
        $where[] = $in;
        return [$where, $args, $join];
    }

    /** Every message of a conversation, oldest first, without bodies. */
    public static function thread(int $threadId, int $viaMessage): array
    {
        $rows = Db::all('SELECT m.*, f.role, f.name folder FROM messages m JOIN folders f ON f.id=m.folder_id WHERE m.thread_id=? ORDER BY m.date_ts, m.id', [$threadId]);
        $via = null;
        foreach ($rows as $r) {
            if ((int) $r['id'] === $viaMessage) {
                $via = $r;
            }
        }
        $hiddenView = $via && in_array($via['role'], ['trash', 'junk'], true);
        $own = self::own();
        $pick = [];
        foreach ($rows as $r) {
            if (in_array($r['role'], ['trash', 'junk'], true) !== (bool) $hiddenView) {
                continue;
            }
            // The same message can sit in Sent and Inbox (mail to yourself). Show one, act on the one that was opened.
            $k = $r['mid_hash'];
            if (!isset($pick[$k]) || (int) $r['id'] === $viaMessage || ($r['role'] === 'inbox' && (int) $pick[$k]['id'] !== $viaMessage)) {
                $pick[$k] = $r;
            }
        }
        if (!$pick) {
            throw new AppError('message_gone', '', 404);
        }
        $msgs = array_map(function ($r) use ($own) {
            $a = json_decode($r['addr_json'], true);
            return [
                'id' => (int) $r['id'],
                'folder' => (int) $r['folder_id'],
                'role' => $r['role'],
                'folder_name' => $r['folder'],
                'from' => ['n' => $r['from_name'], 'e' => $r['from_email'], 'me' => isset($own[$r['from_email']])],
                'to' => $a['to'], 'cc' => $a['cc'], 'bcc' => $a['bcc'], 'reply' => $a['reply'],
                'subject' => $r['subject'],
                'date' => (int) $r['date_ts'],
                'seen' => (bool) $r['seen'],
                'starred' => (bool) $r['flagged'],
                'draft' => $r['role'] === 'drafts',
                'attach' => (bool) $r['has_attach'],
                'snippet' => $r['snippet'],
                'message_id' => $r['message_id'],
            ];
        }, array_values($pick));
        return ['thread' => $threadId, 'account' => (int) $rows[0]['account_id'], 'subject' => $msgs[0]['subject'], 'messages' => $msgs];
    }

    /** @return array<int,array> rows keyed by id, with folder path and role */
    private static function rowsById(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $c) {
            foreach (Db::all('SELECT m.id,m.account_id,m.folder_id,m.uid,m.thread_id,m.mid_hash,m.message_id,m.in_reply_to,m.refs,m.subject,m.from_name,m.from_email,m.addr_json,m.date_ts,f.path,f.role FROM messages m JOIN folders f ON f.id=m.folder_id WHERE m.id IN (' . Db::marks($c) . ')', $c) as $r) {
                $out[(int) $r['id']] = $r;
            }
        }
        return $out;
    }

    public static function row(int $id): array
    {
        return self::rowsById([$id])[$id] ?? throw new AppError('message_gone', '', 404);
    }

    public static function bodies(array $ids): array
    {
        $out = [];
        foreach (self::group(self::rowsById(array_slice($ids, 0, 50)), 'account_id') as $accId => $rows) {
            $out += Body::load($rows, Accounts::get($accId));
        }
        return $out;
    }

    /** Runs $fn(Socket, folder path, uid) for one message. */
    public static function withImap(int $id, callable $fn): mixed
    {
        $r = self::row($id);
        $imap = Imap::forAccount(Accounts::get((int) $r['account_id']));
        try {
            return Imap::guard(fn() => $fn($imap, $r['path'], (int) $r['uid'], $r));
        } finally {
            Sync::close($imap);
        }
    }

    private static function group(array $rows, string $key): array
    {
        $g = [];
        foreach ($rows as $r) {
            $g[(int) $r[$key]][] = $r;
        }
        return $g;
    }

    /**
     * Applies one action to a set of messages.
     * @return array{undo:array} [message id, previous folder id] pairs for moves
     */
    public static function act(string $op, array $ids, array $opt = []): array
    {
        $flags = ['read' => ['seen', 1], 'unread' => ['seen', 0], 'star' => ['flagged', 1], 'unstar' => ['flagged', 0]];
        $moves = ['archive' => 'archive', 'junk' => 'junk', 'trash' => 'trash', 'inbox' => 'inbox'];
        $undo = [];
        $rows = self::rowsById($ids);
        $target = null;
        if ($op === 'move') {
            $target = Db::one('SELECT * FROM folders WHERE id=?', [(int) ($opt['folder'] ?? 0)]) ?? throw new AppError('folder_missing');
            $rows = array_filter($rows, fn($r) => $r['account_id'] === $target['account_id']);
        } elseif ($op === 'restore') {
            $back = [];
            foreach ($opt['undo'] ?? [] as [$mid, $fid]) {
                $back[(int) $mid] = (int) $fid;
            }
            $rows = self::rowsById(array_keys($back));
        } elseif (!isset($flags[$op]) && !isset($moves[$op]) && $op !== 'delete') {
            throw new AppError('bad_request', $op, 400);
        }

        foreach (self::group($rows, 'account_id') as $accId => $accRows) {
            $acc = Accounts::get($accId);
            $imap = Imap::forAccount($acc);
            try {
                $work = function () use ($op, $flags, $moves, $imap, $acc, $accId, $accRows, $target, &$undo, &$back) {
                    if ($op === 'restore') {
                        foreach ($accRows as $i => $r) {
                            $accRows[$i]['_to'] = $back[(int) $r['id']];
                        }
                        foreach (self::group($accRows, '_to') as $fid => $set) {
                            $dst = Db::one('SELECT * FROM folders WHERE id=? AND account_id=?', [$fid, $accId]) ?? throw new AppError('folder_missing');
                            foreach (self::group($set, 'folder_id') as $rs) {
                                self::move($imap, $acc, $rs, $dst);
                            }
                        }
                        return;
                    }
                    $gmail = Imap::isGmail($imap);
                    if ($gmail) {
                        $accRows = self::oneCopy($accRows);
                    }
                    $dst = $target ?? (isset($moves[$op]) ? Sync::roleFolder($imap, $accId, $moves[$op]) : null);
                    foreach (self::group($accRows, 'folder_id') as $fid => $rs) {
                        if (isset($flags[$op])) {
                            [$col, $on] = $flags[$op];
                            $imap->store($rs[0]['path'], ['ids' => Imap::ids(array_column($rs, 'uid')), ($on ? 'add' : 'remove') => ["\\$col"]]);
                            $mid = array_column($rs, 'id');
                            Db::exec("UPDATE messages SET $col=$on WHERE id IN (" . Db::marks($mid) . ')', $mid);
                            if ($gmail) {
                                $h = array_column($rs, 'mid_hash');
                                Db::exec("UPDATE messages SET $col=$on WHERE account_id=? AND mid_hash IN (" . Db::marks($h) . ')', [$accId, ...$h]);
                            }
                        } elseif ($op === 'delete') {
                            self::expunge($imap, $accId, $rs);
                        } elseif ($fid !== (int) $dst['id']) {
                            foreach (self::move($imap, $acc, $rs, $dst) as $mid) {
                                $undo[] = [$mid, $fid];
                            }
                        }
                    }
                };
                Db::locked($accId, fn() => Imap::guard($work));
            } finally {
                Sync::close($imap);
            }
        }
        return ['undo' => $undo];
    }

    /**
     * A Gmail message is listed once for each label it has. Acting on one of
     * them is enough, and acting on all would strip labels nobody asked to
     * remove. Inbox comes first, All Mail last.
     */
    private static function oneCopy(array $rows): array
    {
        $rank = fn($r) => ['inbox' => 0, 'archive' => 2][$r['role']] ?? 1;
        $pick = [];
        foreach ($rows as $r) {
            $k = $r['mid_hash'];
            if (!isset($pick[$k]) || $rank($r) < $rank($pick[$k])) {
                $pick[$k] = $r;
            }
        }
        return array_values($pick);
    }

    /** Moves messages that share a folder. @return int[] ids that can be moved back */
    private static function move(Socket $imap, array $acc, array $rows, array $dst): array
    {
        $src = $rows[0]['path'];
        $gmail = Imap::isGmail($imap);
        $binned = fn($role) => in_array($role, ['trash', 'junk'], true);
        // On Gmail, All Mail holds everything and cannot be left, and returning to the inbox must not cost a message its label.
        $leave = !$gmail || $binned($rows[0]['role']) || ($rows[0]['role'] !== 'archive' && $dst['role'] !== 'inbox');
        $map = $imap->copy($src, $dst['path'], ['ids' => Imap::ids(array_column($rows, 'uid')), 'move' => $leave]);
        $map = is_array($map) ? $map : [];
        $kept = [];
        $lost = false;
        foreach ($rows as $r) {
            $uid = (int) ($map[(int) $r['uid']] ?? 0);
            if (!$uid && $r['message_id'] !== '') {
                // No UIDPLUS: look the message up in its new home.
                $q = new \Horde_Imap_Client_Search_Query();
                $q->headerText('Message-ID', $r['message_id']);
                $found = $imap->search($dst['path'], $q)['match']->ids;
                $uid = $found ? max($found) : 0;
            }
            Db::exec('DELETE FROM messages WHERE folder_id=? AND uid=? AND id<>?', [$dst['id'], $uid, $r['id']]);
            if ($uid && $dst['selectable']) {
                Db::exec('UPDATE messages SET folder_id=?, uid=?, draft=IF(?,draft,0) WHERE id=?', [$dst['id'], $uid, (int) ($dst['role'] === 'drafts'), $r['id']]);
                $kept[] = (int) $r['id'];
            } else {
                Db::exec('DELETE FROM messages WHERE id=?', [$r['id']]);
                $lost = true;
            }
        }
        if ($gmail) {
            if ($binned($dst['role'])) {
                // Binning takes every other label off too.
                $h = array_column($rows, 'mid_hash');
                Db::exec("DELETE m FROM messages m JOIN folders f ON f.id=m.folder_id WHERE m.account_id=? AND COALESCE(f.role,'') NOT IN (" . self::HIDDEN . ') AND m.mid_hash IN (' . Db::marks($h) . ')', [$acc['id'], ...$h]);
            }
            // What is left under other labels, and in the archive, is for the next sync to look at.
            Db::exec("UPDATE folders SET sig='stale' WHERE account_id=? AND sig<>'' AND (id=? OR role='archive')", [$acc['id'], $rows[0]['folder_id']]);
        }
        if ($lost) {
            Sync::quick($imap, $acc, (int) $dst['id']);
        }
        return $kept;
    }

    /** Removes messages that share a folder for good. */
    public static function expunge(Socket $imap, int $accountId, array $rows): void
    {
        $path = $rows[0]['path'];
        $uids = array_column($rows, 'uid');
        if (Imap::isGmail($imap) && !in_array($rows[0]['role'], ['trash', 'junk'], true)) {
            // Expunging under a label only takes the label off. From Trash it is really gone.
            $trash = Sync::roleFolder($imap, $accountId, 'trash')['path'];
            $map = $imap->copy($path, $trash, ['ids' => Imap::ids($uids), 'move' => true]);
            [$path, $uids] = [$trash, is_array($map) ? array_values($map) : []];
        }
        if ($uids) {
            $ids = Imap::ids($uids);
            $imap->store($path, ['ids' => $ids, 'add' => ['\\deleted']]);
            $imap->expunge($path, ['ids' => $ids]);
        }
        $mid = array_column($rows, 'id');
        Db::exec('DELETE FROM messages WHERE id IN (' . Db::marks($mid) . ')', $mid);
    }

    /** Empties Trash or Spam, for one account or all of them. */
    public static function emptyRole(string $role, int $accountId): void
    {
        if (!in_array($role, ['trash', 'junk'], true)) {
            throw new AppError('bad_request', $role, 400);
        }
        foreach (Db::all('SELECT * FROM folders WHERE role=?' . ($accountId ? ' AND account_id=' . $accountId : ''), [$role]) as $f) {
            $imap = Imap::forAccount(Accounts::get((int) $f['account_id']));
            try {
                Imap::guard(function () use ($imap, $f) {
                    if ($uids = Imap::search($imap, $f['path'])) {
                        $ids = Imap::ids($uids);
                        $imap->store($f['path'], ['ids' => $ids, 'add' => ['\\deleted']]);
                        $imap->expunge($f['path'], ['ids' => $ids]);
                    }
                });
                Db::exec('DELETE FROM messages WHERE folder_id=?', [$f['id']]);
            } finally {
                Sync::close($imap);
            }
        }
    }
}
