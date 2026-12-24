<?php
declare(strict_types=1);

namespace CithiBox;

use Horde_Imap_Client as H;
use Horde_Imap_Client_Socket as Socket;

/**
 * Mirrors mailbox headers into the database.
 *
 * Each pass compares the server's UID list with ours, so it is safe to stop
 * anywhere and run again: new mail, deletions and flag changes made in any
 * other client all show up as a difference between two lists.
 */
final class Sync
{
    private const CHUNK = 100;
    private const FOLDER_LIST_TTL = 900;
    private const FULL_CHECK_TTL = 600;
    private const TEXT_BYTES = 8192;
    private const HTML_BYTES = 49152;
    private const TEXT_STORED = 4000;

    /** Folders the server fills with copies of mail that lives elsewhere. Gmail's All Mail is the exception, see folders(). */
    private const VIRTUAL = ['all', 'flagged', 'important'];

    /** Exchange also lists folders that hold no mail. Their names are reserved, so a mail folder cannot be called this. */
    private const NOT_MAIL = ['Calendar', 'Contacts', 'Journal', 'Notes', 'Outbox', 'Sync Issues', 'Tasks'];

    /**
     * Runs for roughly $budget seconds and reports whether anything is left.
     * @return array{done:bool,changed:bool,pending:int,total:int,new:array}
     */
    public static function account(array $acc, float $budget = 8.0, bool $force = false): array
    {
        $id = (int) $acc['id'];
        $lock = "sync_$id";
        if (!Db::lock($lock, 0)) {
            return ['done' => true, 'busy' => true, 'changed' => false, 'new' => []] + self::progress($id);
        }
        $start = microtime(true);
        $out = ['done' => true, 'changed' => false, 'new' => []];
        $imap = null;
        try {
            $imap = Imap::forAccount($acc);
            Imap::guard(function () use ($acc, $id, $imap, $force, $start, $budget, &$out) {
                if ($force || time() - (int) $acc['folders_at'] > self::FOLDER_LIST_TTL) {
                    $out['changed'] = self::folders($imap, $id) || $out['changed'];
                }
                $folders = self::ordered($id);
                $stat = self::statuses($imap, $folders);
                foreach ($folders as $f) {
                    if (!($st = $stat[$f['path']] ?? null)) {
                        continue;
                    }
                    do {
                        $r = self::folder($imap, $acc, $f, $st, $force);
                        $out['changed'] = $out['changed'] || $r['changed'];
                        array_push($out['new'], ...$r['new']);
                        $f = Db::one('SELECT * FROM folders WHERE id=?', [$f['id']]);
                        if (microtime(true) - $start > $budget) {
                            $out['done'] = false;
                            return;
                        }
                    } while ($f['pending'] > 0);
                }
            });
            Db::exec("UPDATE accounts SET synced_at=?, sync_error='' WHERE id=?", [time(), $id]);
        } catch (AppError $e) {
            Db::exec('UPDATE accounts SET sync_error=? WHERE id=?', [$e->key, $id]);
            throw $e;
        } finally {
            Db::unlock($lock);
            self::close($imap);
        }
        return $out + self::progress($id);
    }

    public static function close(?Socket $imap): void
    {
        try {
            $imap?->logout();
        } catch (\Throwable) {
        }
    }

    private static function progress(int $accountId): array
    {
        $r = Db::one('SELECT COALESCE(SUM(pending),0) p, COALESCE(SUM(total),0) t FROM folders WHERE account_id=?', [$accountId]);
        return ['pending' => (int) $r['p'], 'total' => (int) $r['t']];
    }

    /** Inbox first, so new mail appears before the archive is fetched. */
    private static function ordered(int $accountId): array
    {
        return Db::all("SELECT * FROM folders WHERE account_id=? AND selectable=1
            ORDER BY CASE role WHEN 'inbox' THEN 1 WHEN 'sent' THEN 2 WHEN 'drafts' THEN 3 WHEN 'archive' THEN 5 WHEN 'junk' THEN 6 WHEN 'trash' THEN 7 ELSE 4 END, name", [$accountId]);
    }

    private static function statuses(Socket $imap, array $folders): array
    {
        if (!$folders) {
            return [];
        }
        $want = H::STATUS_MESSAGES | H::STATUS_UIDNEXT | H::STATUS_UIDVALIDITY | H::STATUS_UNSEEN;
        if ($imap->capability->query('CONDSTORE')) {
            $want |= H::STATUS_HIGHESTMODSEQ;
        }
        return $imap->status(array_column($folders, 'path'), $want);
    }

    /** Refreshes the folder list. */
    public static function folders(Socket $imap, int $accountId): bool
    {
        $rows = [];
        $gmail = Imap::isGmail($imap);
        $exchange = Db::val('SELECT imap_host FROM accounts WHERE id=?', [$accountId]) === Microsoft::IMAP;
        foreach ($imap->listMailboxes('*', H::MBOX_ALL, ['attributes' => true, 'special_use' => true]) as $path => $info) {
            $path = (string) $path;
            $attr = array_map('strtolower', $info['attributes'] ?? []);
            $delim = (string) ($info['delimiter'] ?? '') ?: '.';
            if (in_array('\\nonexistent', $attr, true)) {
                continue;
            }
            $parts = explode($delim, $path);
            $role = strtoupper($path) === 'INBOX' ? 'inbox' : null;
            foreach (['sent', 'drafts', 'trash', 'junk', 'archive', ...self::VIRTUAL] as $r) {
                if ($role === null && in_array("\\$r", $attr, true)) {
                    $role = $r;
                }
            }
            if ($gmail && $role === 'all') {
                $role = 'archive'; // archived mail has no other home on Gmail
            }
            $rows[$path] = [
                'declared' => $role !== null,
                'role' => $role ?? ($gmail ? null : self::guessRole(end($parts))), // a label named "Trash" is just a label
                'name' => self::label($parts),
                'delimiter' => $delim,
                'selectable' => (int) (!in_array('\\noselect', $attr, true) && !in_array($role, self::VIRTUAL, true) && !($exchange && in_array($parts[0], self::NOT_MAIL, true))),
            ];
        }
        // One folder per role: what the server declares beats what the name suggests.
        uasort($rows, fn($a, $b) => $b['declared'] <=> $a['declared']);
        $used = [];
        foreach ($rows as $path => $r) {
            if ($r['role'] !== null && isset($used[$r['role']])) {
                $rows[$path]['role'] = null;
            }
            $used[$r['role'] ?? ''] = true;
        }

        $changed = false;
        $keep = [];
        foreach ($rows as $path => $r) {
            $keep[] = $hash = md5((string) $path);
            $changed = Db::exec(
                'INSERT INTO folders (account_id,path,path_hash,name,delimiter,role,selectable) VALUES (?,?,?,?,?,?,?)
                 ON CONFLICT DO UPDATE SET name=excluded.name, delimiter=excluded.delimiter, role=excluded.role, selectable=excluded.selectable
                 WHERE (name, delimiter, role, selectable) IS NOT (excluded.name, excluded.delimiter, excluded.role, excluded.selectable)',
                [$accountId, $path, $hash, $r['name'], $r['delimiter'], $r['role'], $r['selectable']]
            ) > 0 || $changed;
        }
        if ($keep) {
            $changed = Db::exec('DELETE FROM folders WHERE account_id=? AND path_hash NOT IN (' . Db::marks($keep) . ')', [$accountId, ...$keep]) > 0 || $changed;
        }
        Db::exec('UPDATE accounts SET folders_at=? WHERE id=?', [time(), $accountId]);
        return $changed;
    }

    private static function label(array $parts): string
    {
        if (count($parts) > 1 && strtoupper($parts[0]) === 'INBOX') {
            array_shift($parts);
        }
        return implode('/', $parts);
    }

    private static function guessRole(string $leaf): ?string
    {
        return match (strtolower(trim($leaf))) {
            'sent', 'sent items', 'sent messages', 'sent mail', 'sent-mail' => 'sent',
            'draft', 'drafts' => 'drafts',
            'trash', 'deleted', 'deleted items', 'deleted messages', 'bin' => 'trash',
            'junk', 'spam', 'junk e-mail', 'junk email', 'bulk mail' => 'junk',
            'archive', 'archives' => 'archive',
            default => null,
        };
    }

    /** Finds the folder for a role, creating it on the server if the mailbox has none. */
    public static function roleFolder(Socket $imap, int $accountId, string $role): array
    {
        $find = fn() => Db::one('SELECT * FROM folders WHERE account_id=? AND role=?', [$accountId, $role]);
        if ($f = $find()) {
            return $f;
        }
        if (Imap::isGmail($imap)) {
            // Its own folders always exist, but each can be hidden from mail apps. A label of the same name would do nothing.
            throw new AppError('gmail_folder_hidden', ['sent' => 'Sent Mail', 'drafts' => 'Drafts', 'trash' => 'Trash', 'junk' => 'Spam', 'archive' => 'All Mail'][$role]);
        }
        $name = ['sent' => 'Sent', 'drafts' => 'Drafts', 'trash' => 'Trash', 'junk' => 'Junk', 'archive' => 'Archive'][$role];
        $nested = Db::one("SELECT delimiter FROM folders WHERE account_id=? AND path LIKE 'INBOX_%' LIMIT 1", [$accountId]);
        $path = $nested ? 'INBOX' . $nested['delimiter'] . $name : $name;
        try {
            $imap->createMailbox($path);
        } catch (\Horde_Imap_Client_Exception $e) {
            if ($nested) {
                throw $e;
            }
            $path = "INBOX.$name"; // Courier and some Dovecot setups only allow folders below INBOX.
            $imap->createMailbox($path);
        }
        try {
            $imap->subscribeMailbox($path);
        } catch (\Horde_Imap_Client_Exception) {
        }
        self::folders($imap, $accountId);
        return $find() ?? throw new AppError('folder_missing', $role);
    }

    /**
     * Brings one folder one step closer to the server.
     * @return array{changed:bool,new:array}
     */
    private static function folder(Socket $imap, array $acc, array $f, array $st, bool $force = false): array
    {
        $sig = implode(':', [$st['uidvalidity'] ?? 0, $st['uidnext'] ?? 0, $st['messages'] ?? 0, $st['unseen'] ?? 0, $st['highestmodseq'] ?? '-']);
        // Archiving in Gmail only takes a label off, which need not show in All Mail's status.
        $labels = $f['role'] === 'archive' && Imap::isGmail($imap);
        $fresh = (!empty($st['highestmodseq']) && !$labels) || time() - (int) $f['checked_at'] < self::FULL_CHECK_TTL;
        if (!$force && $sig === $f['sig'] && !$f['pending'] && $fresh) {
            return ['changed' => false, 'new' => []];
        }
        return Db::locked((int) $acc['id'], fn() => self::reconcile($imap, $acc, $f, $st, $sig));
    }

    private static function reconcile(Socket $imap, array $acc, array $f, array $st, string $sig): array
    {
        $fid = (int) $f['id'];
        $changed = false;
        if ((int) $f['uidvalidity'] !== (int) $st['uidvalidity']) {
            // The server renumbered this folder; nothing we stored for it can be trusted.
            $changed = Db::exec('DELETE FROM messages WHERE folder_id=?', [$fid]) > 0;
            Db::exec('UPDATE folders SET uidvalidity=? WHERE id=?', [$st['uidvalidity'], $fid]);
            $f['uidvalidity'] = $st['uidvalidity'];
        }

        if ($f['role'] === 'archive' && Imap::isGmail($imap)) {
            try {
                $server = Imap::archived($imap, $f['path']);
            } catch (\Horde_Imap_Client_Exception_ServerResponse $e) {
                // Without the filter this folder would repeat the whole mailbox. Better to go without it than to lose the rest.
                error_log('Gmail archive: ' . $e->getMessage() . ' ' . $e->details);
                Db::exec('UPDATE folders SET pending=0, sig=?, checked_at=? WHERE id=?', [$sig, time(), $fid]);
                return ['changed' => $changed, 'new' => []];
            }
        } else {
            $server = Imap::search($imap, $f['path']);
        }
        $onServer = array_fill_keys($server, true);
        $local = $gone = [];
        foreach (Db::all('SELECT uid,id,seen,flagged,answered FROM messages WHERE folder_id=?', [$fid]) as $r) {
            if (isset($onServer[$r['uid']])) {
                $local[$r['uid']] = $r;
            } else {
                $gone[] = $r['id'];
            }
        }
        foreach (array_chunk($gone, 500) as $ids) {
            Db::exec('DELETE FROM messages WHERE id IN (' . Db::marks($ids) . ')', $ids);
            $changed = true;
        }

        $changed = ($local && self::flags($imap, $f, $local)) || $changed;

        $missing = array_values(array_filter($server, fn($u) => !isset($local[$u])));
        rsort($missing);
        $cap = (int) config('max_messages_per_folder', 0);
        if ($cap > 0) {
            $missing = array_slice($missing, 0, max(0, $cap - count($local)));
        }
        $new = [];
        if ($missing) {
            $added = self::fetchBatch($imap, $acc, $f, array_slice($missing, 0, self::CHUNK));
            $changed = true;
            // An empty signature means first import: old mail, not news.
            if ($f['role'] === 'inbox' && $f['sig'] !== '' && !$f['pending']) {
                foreach ($added as $m) {
                    if (!$m['seen'] && $m['date_ts'] > time() - 86400) {
                        $new[] = ['from' => $m['from_name'] ?: $m['from_email'], 'subject' => $m['subject'], 'thread' => $m['thread_id']];
                    }
                }
            }
        }
        Db::exec('UPDATE folders SET total=?, pending=?, sig=?, checked_at=? WHERE id=?', [count($server), max(0, count($missing) - self::CHUNK), $sig, time(), $fid]);
        return ['changed' => $changed, 'new' => $new];
    }

    /** Picks up whatever just landed in a folder we wrote to ourselves. */
    public static function quick(Socket $imap, array $acc, int $folderId): void
    {
        $f = Db::one('SELECT * FROM folders WHERE id=?', [$folderId]);
        if ($f['selectable']) {
            self::folder($imap, $acc, $f, self::statuses($imap, [$f])[$f['path']], true);
        }
    }

    private static function flags(Socket $imap, array $f, array $local): bool
    {
        $changed = false;
        foreach (['seen' => '\\seen', 'flagged' => '\\flagged', 'answered' => '\\answered'] as $col => $flag) {
            // Ask for the smaller set: nearly everything is read, hardly anything is starred.
            $invert = $col === 'seen';
            $hits = array_fill_keys(Imap::search($imap, $f['path'], $flag, !$invert), true);
            $diff = [0 => [], 1 => []];
            foreach ($local as $uid => $r) {
                $want = (int) (isset($hits[$uid]) !== $invert);
                if ($want !== (int) $r[$col]) {
                    $diff[$want][] = $r['id'];
                }
            }
            foreach ($diff as $v => $ids) {
                foreach (array_chunk($ids, 500) as $c) {
                    Db::exec("UPDATE messages SET $col=$v WHERE id IN (" . Db::marks($c) . ')', $c);
                    $changed = true;
                }
            }
        }
        return $changed;
    }

    private static function fetchBatch(Socket $imap, array $acc, array $f, array $uids): array
    {
        $q = new \Horde_Imap_Client_Fetch_Query();
        $q->envelope();
        $q->flags();
        $q->size();
        $q->imapDate();
        $q->structure();
        $q->headers('refs', ['references'], ['peek' => true]);
        $res = $imap->fetch($f['path'], $q, ['ids' => Imap::ids($uids)]);

        // Pull the start of each text part, one round trip per distinct part number.
        $want = $parts = $texts = [];
        foreach ($res as $uid => $d) {
            if ($p = Body::map($d->getStructure())['preview']) {
                $parts[$uid] = $p;
                $want[$p->getMimeId() . '|' . ($p->getSubType() === 'html' ? self::HTML_BYTES : self::TEXT_BYTES)][] = $uid;
            }
        }
        foreach ($want as $k => $ids) {
            [$pid, $len] = explode('|', $k);
            $bq = new \Horde_Imap_Client_Fetch_Query();
            $bq->bodyPart($pid, ['peek' => true, 'start' => 0, 'length' => (int) $len]);
            foreach ($imap->fetch($f['path'], $bq, ['ids' => Imap::ids($ids)]) as $uid => $d) {
                $p = $parts[$uid];
                $t = Text::toUtf8(Text::decode((string) $d->getBodyPart($pid), Body::encodingOf($p)), $p->getCharset());
                $texts[$uid] = $p->getSubType() === 'html' ? Text::fromHtml($t) : $t;
            }
        }

        $rows = [];
        foreach ($res as $uid => $d) {
            $rows[] = self::row($acc, $f, (int) $uid, $d, $texts[$uid] ?? '');
        }
        return Db::tx(function () use ($rows, $acc, $f) {
            $threads = self::assignThreads((int) $acc['id'], $rows);
            $own = array_fill_keys(array_map('strtolower', Db::col('SELECT email FROM accounts')), true);
            foreach ($rows as $i => $r) {
                $text = $r['_text'];
                unset($r['_text'], $r['_hashes']);
                $r['thread_id'] = $threads[$i];
                $rows[$i] = $r;
                $id = Db::insert('messages', $r);
                if ($text !== '') {
                    Db::insert('message_text', ['message_id' => $id, 'body' => $text]);
                }
                Contacts::learn($r, $f['role'], $own);
            }
            return $rows;
        });
    }

    private static function row(array $acc, array $f, int $uid, \Horde_Imap_Client_Data_Fetch $d, string $text): array
    {
        $e = $d->getEnvelope();
        $flags = $d->getFlags();
        $from = self::addresses($e->from)[0] ?? ['n' => '', 'e' => ''];
        $mid = self::refIds((string) $e->message_id)[0] ?? '';
        $irt = self::refIds((string) $e->in_reply_to)[0] ?? '';
        $refs = self::refIds((string) $d->getHeaders('refs'));
        $ts = $d->getImapDate()->getTimestamp();
        if ($ts <= 0) {
            $ts = max(1, $e->date->getTimestamp());
        }
        // Without a Message-ID the folder position is the only stable identity.
        $midHash = md5($mid !== '' ? $mid : "cithibox-{$f['id']}-{$f['uidvalidity']}-$uid");
        $hashes = [$midHash, ...array_map('md5', array_filter([...$refs, $irt], fn($r) => $r !== ''))];
        return [
            'account_id' => (int) $acc['id'],
            'folder_id' => (int) $f['id'],
            'uid' => $uid,
            'mid_hash' => $midHash,
            'message_id' => $mid,
            'in_reply_to' => $irt,
            'refs' => implode(' ', array_slice($refs, -50)),
            'subject' => mb_substr(self::clean((string) $e->subject), 0, 2000),
            'from_name' => mb_substr($from['n'], 0, 255),
            'from_email' => mb_substr($from['e'], 0, 255),
            'addr_json' => json_encode([
                'to' => self::addresses($e->to),
                'cc' => self::addresses($e->cc),
                'bcc' => self::addresses($e->bcc),
                'reply' => self::addresses($e->reply_to),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'date_ts' => $ts,
            'size' => (int) $d->getSize(),
            'seen' => (int) in_array('\\seen', $flags, true),
            'flagged' => (int) in_array('\\flagged', $flags, true),
            'answered' => (int) in_array('\\answered', $flags, true),
            'draft' => (int) (in_array('\\draft', $flags, true) || $f['role'] === 'drafts'),
            'has_attach' => (int) Body::hasAttachment($d->getStructure()),
            'snippet' => Text::snippet($text),
            '_text' => mb_substr($text, 0, self::TEXT_STORED),
            '_hashes' => array_values(array_unique($hashes)),
        ];
    }

    /** "References: <a@b> <c@d>" => ['a@b','c@d'] */
    private static function refIds(string $header): array
    {
        if (preg_match_all('/<([^<>\s]+)>/', $header, $m)) {
            return $m[1];
        }
        $bare = trim(preg_replace('/^[\w-]+:\s*/', '', $header));
        return $bare !== '' && !preg_match('/\s/', $bare) ? [$bare] : [];
    }

    private static function clean(string $s): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($s, 'UTF-8')) ?? '');
    }

    private static function addresses(?iterable $list): array
    {
        $out = [];
        foreach ($list ?? [] as $a) {
            $email = $a instanceof \Horde_Mail_Rfc822_Address ? strtolower((string) $a->bare_address_idn) : '';
            if ($email !== '') {
                $out[] = ['n' => self::clean((string) $a->personal), 'e' => mb_scrub($email, 'UTF-8')];
            }
        }
        return $out;
    }

    /**
     * Groups messages into conversations by the Message-IDs they mention.
     * Replies usually arrive here before their parents (we import newest
     * first), so ids that are only referenced are remembered too, and two
     * conversations are merged when a late message turns out to link them.
     *
     * @return int[] thread id for each row
     */
    private static function assignThreads(int $accountId, array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $h = $r['_hashes'];
            $known = [];
            foreach (Db::all('SELECT ref_hash, thread_id FROM thread_refs WHERE account_id=? AND ref_hash IN (' . Db::marks($h) . ')', [$accountId, ...$h]) as $x) {
                $known[$x['ref_hash']] = (int) $x['thread_id'];
            }
            $ids = array_values(array_unique($known));
            sort($ids);
            $tid = $ids[0] ?? Db::insert('threads', ['account_id' => $accountId]);
            foreach (array_slice($ids, 1) as $dup) {
                Db::exec('UPDATE messages SET thread_id=? WHERE thread_id=?', [$tid, $dup]);
                Db::exec('UPDATE thread_refs SET thread_id=? WHERE thread_id=?', [$tid, $dup]);
                Db::exec('DELETE FROM threads WHERE id=?', [$dup]);
                $out = array_map(fn($t) => $t === $dup ? $tid : $t, $out);
            }
            foreach (array_diff($h, array_keys($known)) as $new) {
                Db::exec('INSERT OR IGNORE INTO thread_refs (account_id, ref_hash, thread_id) VALUES (?,?,?)', [$accountId, $new, $tid]);
            }
            $out[$i] = $tid;
        }
        return $out;
    }
}
