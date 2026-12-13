<?php
declare(strict_types=1);

namespace CithiBox;

use Horde_Imap_Client_Socket as Socket;
use PHPMailer\PHPMailer\PHPMailer;

/** Writing mail: starting points for replies, drafts and sending. */
final class Mailer
{
    /** Tests catch outgoing mail here instead of handing it to an SMTP server: fn(PHPMailer $built): void */
    public static ?\Closure $deliver = null;

    /** What the compose window needs to start a reply, a forward or to reopen a draft. */
    public static function prepare(string $mode, int $id): array
    {
        $r = Messages::row($id);
        $acc = Accounts::get((int) $r['account_id']);
        $addr = json_decode($r['addr_json'], true);
        $body = Body::load([$r], $acc)[$id];
        if (isset($body['error'])) {
            throw new AppError($body['error'], '', 404);
        }
        $from = ['n' => $r['from_name'], 'e' => $r['from_email']];
        $out = [
            'account' => (int) $r['account_id'],
            'to' => [], 'cc' => [], 'bcc' => [],
            'subject' => $r['subject'],
            'files' => [],
            'ref' => $id,
            'draft' => 0,
            'orig' => ['from' => $from, 'to' => $addr['to'], 'cc' => $addr['cc'], 'date' => (int) $r['date_ts'], 'subject' => $r['subject']],
        ];
        $bare = preg_replace('/^((re|fwd?|aw|sv)\s*:\s*)+/iu', '', $r['subject']);
        $files = array_filter($body['files'], fn($f) => $f['inline']);

        switch ($mode) {
            case 'reply':
            case 'replyall':
                $mine = $r['from_email'] === $acc['email'];
                $out['to'] = $mine ? $addr['to'] : ($addr['reply'] ?: [$from]);
                if ($mode === 'replyall') {
                    $skip = array_fill_keys([$acc['email'], ...array_column($out['to'], 'e')], true);
                    foreach ([...($mine ? [] : $addr['to']), ...$addr['cc']] as $a) {
                        if (!isset($skip[$a['e']])) {
                            $skip[$a['e']] = true;
                            $out['cc'][] = $a;
                        }
                    }
                }
                $out['subject'] = "Re: $bare";
                break;
            case 'forward':
                $out['subject'] = "Fwd: $bare";
                $files = $body['files'];
                break;
            case 'draft':
                $out = ['to' => $addr['to'], 'cc' => $addr['cc'], 'bcc' => $addr['bcc'], 'draft' => $id, 'ref' => 0] + $out;
                if ($r['in_reply_to'] !== '') {
                    $out['ref'] = (int) Db::val('SELECT id FROM messages WHERE account_id=? AND mid_hash=? ORDER BY id LIMIT 1', [$r['account_id'], md5($r['in_reply_to'])]);
                }
                $files = $body['files'];
                break;
            default:
                throw new AppError('bad_request', $mode, 400);
        }

        // Copy what has to travel with the new message into the upload area, so saving
        // and sending never depend on the original still being where it was.
        $html = $body['html'];
        if ($files) {
            Messages::withImap($id, function ($imap, $path, $uid) use ($files, $id, &$html, &$out) {
                foreach ($files as $f) {
                    $d = Body::file($imap, $path, $uid, $f['part']);
                    $u = self::store($d['name'], $d['mime'], $d['data']);
                    if ($f['inline']) {
                        $url = 'api.php?a=att&id=' . $id . '&part=' . rawurlencode($f['part']);
                        $html = str_replace($url, 'api.php?a=upl&t=' . $u['token'], $html);
                    } else {
                        $out['files'][] = $u;
                    }
                }
            });
        }
        $out['html'] = $html;
        return $out;
    }

    /** Puts bytes in the upload area. */
    public static function store(string $name, string $mime, string $data): array
    {
        $token = bin2hex(random_bytes(16));
        if (file_put_contents(CB_STORAGE . "/uploads/$token", $data) === false) {
            throw new AppError('upload_failed', '', 500);
        }
        return self::register($token, $name, $mime, strlen($data));
    }

    public static function upload(array $file): array
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new AppError(in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'file_too_big' : 'upload_failed');
        }
        if ($file['size'] > config('max_attachment_mb', 25) * 1048576) {
            throw new AppError('file_too_big', (string) config('max_attachment_mb', 25));
        }
        $token = bin2hex(random_bytes(16));
        if (!move_uploaded_file($file['tmp_name'], CB_STORAGE . "/uploads/$token")) {
            throw new AppError('upload_failed', '', 500);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file(CB_STORAGE . "/uploads/$token") ?: 'application/octet-stream';
        return self::register($token, (string) $file['name'], $mime, (int) $file['size']);
    }

    private static function register(string $token, string $name, string $mime, int $size): array
    {
        $name = mb_substr(trim(preg_replace('~[\x00-\x1F\x7F/\\\\]+~u', '_', mb_scrub($name, 'UTF-8')) ?? ''), 0, 200) ?: 'file';
        Db::insert('uploads', ['token' => $token, 'name' => $name, 'mime' => substr($mime, 0, 190), 'size' => $size, 'created_at' => time()]);
        return ['token' => $token, 'name' => $name, 'mime' => $mime, 'size' => $size];
    }

    /** @return array{name:string,mime:string,path:string,size:int} */
    public static function uploadInfo(string $token): array
    {
        $u = preg_match('/^[0-9a-f]{32}$/', $token) ? Db::one('SELECT * FROM uploads WHERE token=?', [$token]) : null;
        if (!$u || !is_file($path = CB_STORAGE . "/uploads/$token")) {
            throw new AppError('upload_gone', '', 404);
        }
        return $u + ['path' => $path];
    }

    public static function cleanUploads(): void
    {
        foreach (Db::col('SELECT token FROM uploads WHERE created_at < ?', [time() - 7 * 86400]) as $t) {
            @unlink(CB_STORAGE . "/uploads/$t");
            Db::exec('DELETE FROM uploads WHERE token=?', [$t]);
        }
    }

    private static function build(array $in, array $acc, bool $strict): PHPMailer
    {
        $m = Accounts::smtp($acc);
        $m->setFrom($acc['email'], $acc['name'], false);
        $n = 0;
        foreach (['to' => 'addAddress', 'cc' => 'addCC', 'bcc' => 'addBCC'] as $k => $add) {
            foreach ($in[$k] ?? [] as $a) {
                $e = trim((string) ($a['e'] ?? ''));
                if (!PHPMailer::validateAddress($e)) {
                    if ($strict) {
                        throw new AppError('address_invalid', $e);
                    }
                    continue;
                }
                $m->$add($e, trim((string) ($a['n'] ?? '')));
                $n++;
            }
        }
        if ($strict && !$n) {
            throw new AppError('no_recipients');
        }
        $m->Subject = trim((string) ($in['subject'] ?? ''));
        $m->MessageID = '<' . bin2hex(random_bytes(12)) . '.' . time() . '@' . $m->Hostname . '>';

        if ($ref = (int) ($in['ref'] ?? 0)) {
            try {
                $r = Messages::row($ref);
                if ($r['message_id'] !== '') {
                    if (empty($in['forward'])) {
                        $m->addCustomHeader('In-Reply-To', "<{$r['message_id']}>");
                    }
                    $chain = array_slice(array_filter([...explode(' ', $r['refs']), $r['message_id']]), -20);
                    $m->addCustomHeader('References', implode(' ', array_map(fn($x) => "<$x>", array_unique($chain))));
                }
            } catch (AppError) {
                // The original was deleted meanwhile; the reply still goes out, just unthreaded.
            }
        }

        $html = self::embedImages((string) ($in['html'] ?? ''), $m);
        $m->isHTML(true);
        $m->Body = '<div dir="auto" style="font-family:Arial,Helvetica,sans-serif;font-size:14px">' . ($html !== '' ? $html : '<br>') . '</div>';
        $m->AltBody = Text::fromHtml($html) ?: ' ';
        foreach ($in['files'] ?? [] as $token) {
            $u = self::uploadInfo((string) $token);
            $m->addAttachment($u['path'], $u['name'], PHPMailer::ENCODING_BASE64, $u['mime']);
        }
        return $m;
    }

    /** Pictures in the text point at our upload area or are pasted data: URLs; the recipient needs them inside the message. */
    private static function embedImages(string $html, PHPMailer $m): string
    {
        $seen = [];
        return preg_replace_callback('~(<img\b[^>]*?\bsrc=)(["\'])(.*?)\2~is', function ($x) use ($m, &$seen) {
            $src = html_entity_decode($x[3], ENT_QUOTES | ENT_HTML5);
            if (!isset($seen[$src])) {
                $cid = bin2hex(random_bytes(8)) . '@cithibox';
                if (preg_match('~api\.php\?a=upl&t=([0-9a-f]{32})$~', $src, $t)) {
                    $u = self::uploadInfo($t[1]);
                    $m->addEmbeddedImage($u['path'], $cid, $u['name'], PHPMailer::ENCODING_BASE64, $u['mime']);
                } elseif (preg_match('~^data:(image/(png|jpe?g|gif|webp));base64,(.+)$~is', $src, $d)) {
                    $m->addStringEmbeddedImage((string) base64_decode($d[3]), $cid, "image.$d[2]", PHPMailer::ENCODING_BASE64, $d[1]);
                } else {
                    return $x[0];
                }
                $seen[$src] = $cid;
            }
            return $x[1] . '"cid:' . $seen[$src] . '"';
        }, $html) ?? $html;
    }

    /** Headers and body as sent, with Bcc kept for our own copy. */
    private static function ownCopy(PHPMailer $m): string
    {
        $bcc = array_map(fn($a) => $m->addrFormat($a), $m->getBccAddresses());
        return ($bcc ? 'Bcc: ' . implode(",\r\n ", $bcc) . "\r\n" : '') . $m->getSentMIMEMessage();
    }

    /** Appends to a special folder and returns the local id of the new message. */
    private static function append(Socket $imap, array $acc, string $role, string $mime, array $flags): int
    {
        $f = Sync::roleFolder($imap, (int) $acc['id'], $role);
        $uids = $imap->append($f['path'], [['data' => $mime, 'flags' => $flags]])->ids;
        Sync::quick($imap, $acc, (int) $f['id']);
        return (int) Db::val('SELECT id FROM messages WHERE folder_id=? AND uid=?', [$f['id'], $uids ? max($uids) : 0]);
    }

    private static function dropDraft(Socket $imap, array $acc, int $id): void
    {
        $r = Db::one("SELECT m.id,m.uid,f.path,f.role FROM messages m JOIN folders f ON f.id=m.folder_id WHERE m.id=? AND m.account_id=? AND f.role='drafts'", [$id, $acc['id']]);
        if ($r) {
            Messages::expunge($imap, (int) $acc['id'], [$r]);
        }
    }

    /** Saves a draft on the server, replacing the previous copy. */
    public static function saveDraft(array $in): array
    {
        $acc = Accounts::get((int) ($in['account'] ?? 0));
        $m = self::build($in, $acc, false);
        if (!$m->getAllRecipientAddresses()) {
            // PHPMailer refuses to build a message for nobody. Give it someone, then take them out again.
            $m->addAddress('draft@cithibox.invalid');
        }
        $m->preSend();
        $mime = preg_replace('/^To: draft@cithibox\.invalid\r?\n/mi', '', self::ownCopy($m), 1);
        $imap = Imap::forAccount($acc);
        try {
            return Imap::guard(function () use ($imap, $acc, $mime, $in) {
                // New copy first: a failure in between leaves two drafts, never none.
                $id = self::append($imap, $acc, 'drafts', $mime, ['\\draft', '\\seen']);
                if ($old = (int) ($in['draft'] ?? 0)) {
                    $oldAcc = (int) Db::val('SELECT account_id FROM messages WHERE id=?', [$old]);
                    if ($oldAcc && $oldAcc !== (int) $acc['id']) {
                        self::discard($old); // the sender was switched to another account
                    } else {
                        self::dropDraft($imap, $acc, $old);
                    }
                }
                return ['draft' => $id];
            });
        } finally {
            Sync::close($imap);
        }
    }

    public static function discard(int $draftId): void
    {
        Messages::withImap($draftId, fn($imap, $path, $uid, $r) => self::dropDraft($imap, Accounts::get((int) $r['account_id']), $draftId));
    }

    public static function send(array $in): array
    {
        $acc = Accounts::get((int) ($in['account'] ?? 0));
        $m = self::build($in, $acc, true);
        try {
            if (self::$deliver) {
                $m->preSend();
                (self::$deliver)($m);
            } else {
                $m->send();
            }
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            throw Accounts::smtpError($e, $m);
        }

        // It has been delivered. Nothing below may turn that into a reported failure,
        // or the owner would send it twice.
        $warn = null;
        $imap = null;
        try {
            $imap = Imap::forAccount($acc);
            if (!preg_match('/\.(gmail|outlook|office365)\.com$/', $acc['smtp_host'])) {
                self::append($imap, $acc, 'sent', self::ownCopy($m), ['\\seen']);
            } elseif ($sent = (int) Db::val("SELECT id FROM folders WHERE account_id=? AND role='sent'", [$acc['id']])) {
                Imap::guard(fn() => Sync::quick($imap, $acc, $sent)); // Google and Microsoft file a copy themselves; fetch that one
            }
            if ($d = (int) ($in['draft'] ?? 0)) {
                self::dropDraft($imap, $acc, $d);
            }
            if ($ref = (int) ($in['ref'] ?? 0)) {
                $r = Db::one('SELECT m.id,m.uid,f.path FROM messages m JOIN folders f ON f.id=m.folder_id WHERE m.id=? AND m.account_id=?', [$ref, $acc['id']]);
                if ($r) {
                    $fwd = !empty($in['forward']);
                    $imap->store($r['path'], ['ids' => Imap::ids([$r['uid']]), 'add' => [$fwd ? '$Forwarded' : '\\answered']]);
                    if (!$fwd) {
                        Db::update('messages', (int) $r['id'], ['answered' => 1]);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('After send: ' . $e->getMessage());
            $warn = 'sent_copy_failed';
        }
        Sync::close($imap);
        return ['sent' => true, 'warning' => $warn];
    }
}
