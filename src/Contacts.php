<?php
declare(strict_types=1);

namespace CithiBox;

/** Address book built from the mail itself; feeds recipient suggestions. */
final class Contacts
{
    public static function learn(array $msg, ?string $role, array $ownEmails): void
    {
        if (in_array($role, ['junk', 'trash', 'drafts'], true)) {
            return;
        }
        $addr = json_decode($msg['addr_json'], true);
        $mine = isset($ownEmails[$msg['from_email']]);
        $people = $mine ? [...$addr['to'], ...$addr['cc'], ...$addr['bcc']] : [['n' => $msg['from_name'], 'e' => $msg['from_email']]];
        foreach (array_slice($people, 0, 25) as $p) {
            if (!isset($ownEmails[$p['e']]) && !preg_match('/^(no-?reply|do-?not-?reply|mailer-daemon|bounce)/i', $p['e'])) {
                self::touch($p, $msg['date_ts'], $mine);
            }
        }
    }

    private static function touch(array $p, int $ts, bool $sent): void
    {
        if (!filter_var($p['e'], FILTER_VALIDATE_EMAIL) || strlen($p['e']) > 190) {
            return;
        }
        $name = strcasecmp($p['n'], $p['e']) === 0 ? '' : mb_substr($p['n'], 0, 255);
        Db::exec(
            "INSERT INTO contacts (email,name,sent_count,recv_count,last_ts) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               name=IF(VALUES(name)<>'' AND (name='' OR VALUES(last_ts)>=last_ts), VALUES(name), name),
               sent_count=sent_count+VALUES(sent_count), recv_count=recv_count+VALUES(recv_count), last_ts=GREATEST(last_ts,VALUES(last_ts))",
            [strtolower($p['e']), $name, (int) $sent, (int) !$sent, $ts]
        );
    }

    public static function suggest(string $q): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        // People you write to outrank people who only write to you.
        return Db::all(
            'SELECT name n, email e FROM contacts WHERE email LIKE ? OR name LIKE ?
             ORDER BY (sent_count*5 + LEAST(recv_count,20)) DESC, last_ts DESC LIMIT 8',
            [$like, $like]
        );
    }

    public static function trusts(string $email): bool
    {
        return (bool) Db::val('SELECT trust_images FROM contacts WHERE email=?', [$email]);
    }

    public static function trust(string $email): void
    {
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 190) {
            Db::exec('INSERT INTO contacts (email,trust_images) VALUES (?,1) ON DUPLICATE KEY UPDATE trust_images=1', [$email]);
        }
    }
}
