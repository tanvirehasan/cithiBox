<?php
declare(strict_types=1);

namespace CithiBox;

use Horde_Imap_Client_Fetch_Query as FetchQuery;
use Horde_Imap_Client_Socket as Socket;
use Horde_Mime_Part as Part;

/** Finds the readable text and the attachments inside a MIME message. */
final class Body
{
    private const SIGNATURES = ['application/pgp-signature', 'application/pkcs7-signature', 'application/x-pkcs7-signature'];

    /**
     * @return array{show:Part[],preview:?Part,files:Part[]}
     *   show: text parts to display in order; preview: best part for plain text; files: everything else
     */
    public static function map(Part $root): array
    {
        $m = ['show' => [], 'preview' => null, 'files' => []];
        $html = null;
        self::walk($root, $m, $html);
        $m['preview'] ??= $html;
        return $m;
    }

    private static function walk(Part $p, array &$m, ?Part &$html): void
    {
        $type = $p->getType();
        if ($p->getPrimaryType() === 'multipart') {
            $kids = array_values($p->getParts());
            if ($type !== 'multipart/alternative') {
                foreach ($kids as $k) {
                    self::walk($k, $m, $html);
                }
                return;
            }
            // Alternatives run from plainest to richest; show the richest one we can.
            $best = null;
            foreach ($kids as $k) {
                if (self::contains($k, 'text/html') || ($best === null && self::contains($k, 'text/plain'))) {
                    $best = $k;
                }
            }
            foreach ($kids as $k) {
                if ($k === $best) {
                    self::walk($k, $m, $html);
                } elseif ($k->getType() === 'text/plain') {
                    $m['preview'] ??= $k;
                } elseif ($k->getPrimaryType() !== 'multipart' && $k->getType() !== 'text/html') {
                    $m['files'][] = $k; // calendar invitations, mostly
                }
            }
            return;
        }
        $isText = in_array($type, ['text/plain', 'text/html'], true) && $p->getDisposition() !== 'attachment';
        if ($isText && ((string) $p->getName() === '' || !$m['show'])) {
            $m['show'][] = $p;
            if ($type === 'text/plain') {
                $m['preview'] ??= $p;
            } else {
                $html ??= $p;
            }
        } elseif (!in_array($type, self::SIGNATURES, true)) {
            $m['files'][] = $p;
        }
    }

    private static function contains(Part $p, string $type): bool
    {
        if ($p->getType() === $type) {
            return $p->getDisposition() !== 'attachment';
        }
        if ($p->getPrimaryType() === 'multipart') {
            foreach ($p->getParts() as $k) {
                if (self::contains($k, $type)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether to show the paper clip: pictures placed inside the text do not count. */
    public static function hasAttachment(Part $root): bool
    {
        foreach (self::map($root)['files'] as $p) {
            if (!self::isInlineImage($p)) {
                return true;
            }
        }
        return false;
    }

    private static function isInlineImage(Part $p): bool
    {
        return $p->getPrimaryType() === 'image' && (string) $p->getContentId() !== '' && $p->getDisposition() !== 'attachment';
    }

    /** The library keeps this to itself, but truncated previews have to be decoded by hand. */
    public static function encodingOf(Part $p): string
    {
        return (string) (fn() => $this->_transferEncoding)->call($p);
    }

    /**
     * Full content for display, from the local cache or the server.
     * @param array $rows message rows, all from one account
     * @return array<int,array> keyed by message id
     */
    public static function load(array $rows, array $acc): array
    {
        $out = [];
        $todo = [];
        foreach ($rows as $r) {
            $c = Db::one('SELECT html, plain, parts FROM bodies WHERE message_id=?', [$r['id']]);
            if ($c) {
                $out[$r['id']] = self::present($r, $c['html'], $c['plain'], json_decode($c['parts'], true));
            } else {
                $todo[$r['folder_id']][] = $r;
            }
        }
        if (!$todo) {
            return $out;
        }
        $imap = Imap::forAccount($acc);
        Imap::guard(function () use ($imap, $todo, &$out) {
            foreach ($todo as $folderId => $rows) {
                $path = Db::val('SELECT path FROM folders WHERE id=?', [$folderId]);
                foreach ($rows as $r) {
                    $b = self::fetch($imap, $path, (int) $r['uid']);
                    if (!$b) {
                        $out[$r['id']] = ['error' => 'message_gone'];
                        continue;
                    }
                    Db::exec('REPLACE INTO bodies (message_id,html,plain,parts) VALUES (?,?,?,?)', [$r['id'], $b['html'], $b['plain'], json_encode($b['parts'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
                    $out[$r['id']] = self::present($r, $b['html'], $b['plain'], $b['parts']);
                }
            }
        });
        Sync::close($imap);
        return $out;
    }

    private static function fetch(Socket $imap, string $path, int $uid): ?array
    {
        $q = new FetchQuery();
        $q->structure();
        $d = $imap->fetch($path, $q, ['ids' => Imap::ids([$uid])])->first();
        if (!$d || !$d->exists(\Horde_Imap_Client::FETCH_STRUCTURE)) {
            return null;
        }
        $m = self::map($d->getStructure());
        $need = $m['show'];
        if ($m['preview'] && !in_array($m['preview'], $need, true)) {
            $need[] = $m['preview'];
        }
        $text = [];
        if ($need) {
            $q = new FetchQuery();
            foreach ($need as $p) {
                $q->bodyPart($p->getMimeId(), ['peek' => true]);
            }
            $d = $imap->fetch($path, $q, ['ids' => Imap::ids([$uid])])->first();
            foreach ($need as $p) {
                $id = $p->getMimeId();
                $text[$id] = Text::toUtf8(self::decodeFull($p, (string) $d->getBodyPart($id)), $p->getCharset());
                if ($p->getType() === 'text/plain' && strtolower((string) $p->getContentTypeParameter('format')) === 'flowed') {
                    $text[$id] = preg_replace('/(?<!\n--) \r?\n(?!>|-- )/', strtolower((string) $p->getContentTypeParameter('delsp')) === 'yes' ? '' : ' ', $text[$id]);
                }
            }
        }
        $html = '';
        $onlyPlain = true;
        foreach ($m['show'] as $p) {
            $t = $text[$p->getMimeId()];
            if ($p->getType() === 'text/html') {
                $html .= $t;
                $onlyPlain = false;
            } else {
                $html .= Text::plainToHtml($t);
            }
        }
        $pv = $m['preview'];
        $plain = !$pv ? '' : ($pv->getType() === 'text/html' ? Text::fromHtml($text[$pv->getMimeId()]) : $text[$pv->getMimeId()]);

        $files = [];
        foreach ($m['files'] as $p) {
            $cid = trim((string) $p->getContentId(), '<> ');
            $files[] = [
                'part' => $p->getMimeId(),
                'name' => self::fileName($p),
                'mime' => $p->getType(),
                'size' => (int) $p->getBytes(true),
                'cid' => $cid,
                // Hidden from the attachment list only if the text really shows it.
                'inline' => $cid !== '' && $p->getPrimaryType() === 'image' && str_contains($html, $cid),
            ];
        }
        return ['html' => $html, 'plain' => $plain, 'parts' => ['files' => $files, 'is_plain' => $onlyPlain]];
    }

    private static function present(array $row, string $html, string $plain, array $parts): array
    {
        $byCid = [];
        foreach ($parts['files'] as $f) {
            if ($f['cid'] !== '') {
                $byCid[$f['cid']] = 'api.php?a=att&id=' . $row['id'] . '&part=' . rawurlencode($f['part']);
            }
        }
        if ($byCid) {
            $html = preg_replace_callback('~cid:([^"\'\s>)]+)~i', fn($m) => $byCid[rawurldecode(html_entity_decode($m[1]))] ?? $m[0], $html) ?? $html;
        }
        return ['html' => $html, 'plain' => $plain, 'is_plain' => $parts['is_plain'], 'files' => $parts['files'], 'trusted' => Contacts::trusts($row['from_email'])];
    }

    private static function fileName(Part $p): string
    {
        $n = trim(preg_replace('~[\x00-\x1F\x7F/\\\\]+~u', '_', mb_scrub((string) $p->getName(), 'UTF-8')) ?? '');
        if ($n !== '') {
            return mb_substr($n, 0, 200);
        }
        $ext = ['message/rfc822' => 'eml', 'text/calendar' => 'ics', 'text/plain' => 'txt', 'text/html' => 'html', 'image/jpeg' => 'jpg', 'image/svg+xml' => 'svg'][$p->getType()]
            ?? (preg_match('/^[a-z0-9]{2,5}$/', $p->getSubType()) ? $p->getSubType() : 'bin');
        return "attachment-{$p->getMimeId()}.$ext";
    }

    private static function decodeFull(Part $p, string $raw): string
    {
        $enc = self::encodingOf($p);
        if (in_array($enc, ['uuencode', 'x-uuencode', 'x-uue'], true)) {
            $c = clone $p;
            $c->setContents($raw);
            return (string) $c->getContents();
        }
        return Text::decode($raw, $enc);
    }

    /** One decoded attachment. @return array{name:string,mime:string,data:string,cid:string} */
    public static function file(Socket $imap, string $path, int $uid, string $partId): array
    {
        $q = new FetchQuery();
        $q->structure();
        $d = $imap->fetch($path, $q, ['ids' => Imap::ids([$uid])])->first();
        $p = $d && $d->exists(\Horde_Imap_Client::FETCH_STRUCTURE) ? $d->getStructure()->getPart($partId) : null;
        if (!$p) {
            throw new AppError('message_gone', '', 404);
        }
        $q = new FetchQuery();
        $q->bodyPart($partId, ['peek' => true]);
        $d = $imap->fetch($path, $q, ['ids' => Imap::ids([$uid])])->first();
        return [
            'name' => self::fileName($p),
            'mime' => $p->getType(),
            'data' => self::decodeFull($p, (string) $d->getBodyPart($partId)),
            'cid' => trim((string) $p->getContentId(), '<> '),
        ];
    }
}
