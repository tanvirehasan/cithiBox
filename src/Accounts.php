<?php
declare(strict_types=1);

namespace CithiBox;

use PHPMailer\PHPMailer\PHPMailer;

final class Accounts
{
    private const COLORS = ['#0b57d0', '#b3261e', '#146c2e', '#7b4bb7', '#b06000', '#00677f', '#a8306f', '#5b6236'];

    private const PROVIDERS = [
        'gmail.com' => [Imap::GMAIL, 'smtp.gmail.com'],
        'googlemail.com' => [Imap::GMAIL, 'smtp.gmail.com'],
        'yahoo.com' => ['imap.mail.yahoo.com', 'smtp.mail.yahoo.com'],
        'ymail.com' => ['imap.mail.yahoo.com', 'smtp.mail.yahoo.com'],
        'icloud.com' => ['imap.mail.me.com', 'smtp.mail.me.com', 587, 'tls'],
        'zoho.com' => ['imap.zoho.com', 'smtp.zoho.com'],
    ];

    public static function get(int $id): array
    {
        return Db::one('SELECT * FROM accounts WHERE id=?', [$id]) ?? throw new AppError('account_missing', '', 404);
    }

    public static function all(): array
    {
        return Db::all('SELECT * FROM accounts ORDER BY position, id');
    }

    /** Everything the browser may know about an account: never the password. */
    public static function publicView(array $a): array
    {
        unset($a['password_enc'], $a['folders_at'], $a['created_at']);
        $a['verify_cert'] = (bool) $a['verify_cert'];
        $a['signature'] = (string) $a['signature'];
        return $a;
    }

    /** Works out server settings from the address alone. $gmail: the owner says this address lives at Google. */
    public static function detect(string $email, bool $gmail = false): array
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AppError('email_invalid');
        }
        if ($gmail) {
            $domain = 'gmail.com';
        }
        if ($p = self::PROVIDERS[$domain] ?? null) {
            return self::settings($p[0], 993, 'ssl', $p[1], $p[2] ?? 465, $p[3] ?? 'ssl');
        }

        $mx = @dns_get_record($domain, DNS_MX) ?: [];
        usort($mx, fn($a, $b) => $a['pri'] <=> $b['pri']);
        if (preg_match('/(^|\.)google(mail)?\.com$/i', $mx[0]['target'] ?? '')) {
            return self::detect($email, true); // Google Workspace: own domain, Gmail's servers
        }

        if ($ms = Microsoft::hosts($domain, $mx)) {
            return ['microsoft' => true] + Microsoft::servers($ms === 'personal');
        }

        $hosts = [];
        foreach (@dns_get_record("_imaps._tcp.$domain", DNS_SRV) ?: [] as $r) {
            if (!empty($r['target']) && $r['target'] !== '.') {
                $hosts[] = $r['target'];
            }
        }
        array_push($hosts, "mail.$domain", $domain, "imap.$domain");
        foreach (array_slice($mx, 0, 2) as $r) {
            $hosts[] = $r['target'];
        }

        $down = [];
        $badCert = null;
        foreach (array_unique(array_map('strtolower', $hosts)) as $h) {
            $ip = gethostbyname($h);
            if ($ip === $h || isset($down[$ip])) {
                continue; // no such name, or a machine that already did not answer
            }
            [$state, $names] = self::probeTls($h, 993);
            if ($state === 'ok') {
                return self::withSmtp($h, $domain);
            }
            if ($state === 'down') {
                $down[$ip] = true;
                continue;
            }
            // Shared hosting often presents the server's own certificate. If one of the names on it
            // points at this same machine, connecting by that name is fully verified.
            foreach ($names as $alt) {
                if (gethostbyname($alt) === $ip && self::probeTls($alt, 993)[0] === 'ok') {
                    return self::withSmtp($alt, $domain);
                }
            }
            $badCert ??= $h;
        }
        if ($badCert !== null) {
            return ['cert_problem' => true] + self::withSmtp($badCert, $domain);
        }
        return ['not_found' => true] + self::settings("mail.$domain", 993, 'ssl', "mail.$domain", 465, 'ssl');
    }

    /** Pairs an incoming server with its outgoing one: usually the same machine, sometimes a sibling. */
    private static function withSmtp(string $host, string $domain): array
    {
        $srv = array_column(@dns_get_record("_submissions._tcp.$domain", DNS_SRV) ?: [], 'target');
        $maybe = array_unique(array_filter([...$srv, $host, preg_replace('/^imap\./', 'smtp.', $host), "smtp.$domain"], fn($h) => $h !== '' && $h !== '.'));
        foreach ($maybe as $h) {
            if (gethostbyname($h) !== $h && self::probeTls($h, 465)[0] === 'ok') {
                return self::settings($host, 993, 'ssl', $h, 465, 'ssl');
            }
        }
        return self::settings($host, 993, 'ssl', $host, 587, 'tls');
    }

    private static function settings(string $ih, int $ip, string $is, string $sh, int $sp, string $ss): array
    {
        return ['imap_host' => $ih, 'imap_port' => $ip, 'imap_secure' => $is, 'smtp_host' => $sh, 'smtp_port' => $sp, 'smtp_secure' => $ss];
    }

    /**
     * Can we reach this server over verified TLS?
     * @return array{0:string,1:string[]} state ok|cert|down, plus the names on a certificate that did not match
     */
    private static function probeTls(string $host, int $port): array
    {
        $why = '';
        $open = static function (array $ssl) use ($host, $port, &$why) {
            $why = '';
            $ctx = stream_context_create(['ssl' => $ssl + Imap::tlsOptions($host, true)]);
            set_error_handler(static function ($no, $msg) use (&$why) {
                $why .= $msg;
                return true;
            });
            try {
                return [stream_socket_client("ssl://$host:$port", $no, $err, 8, STREAM_CLIENT_CONNECT, $ctx), $ctx];
            } finally {
                restore_error_handler();
            }
        };
        [$s] = $open([]);
        if ($s) {
            fclose($s);
            return ['ok', []];
        }
        // Only a complaint about the certificate counts as one; slow or closed servers are simply not there.
        if (!preg_match('/certificate|CN=/i', $why)) {
            return ['down', []];
        }
        // Trusted chain, wrong name? Then the certificate tells us the right one.
        [$s, $ctx] = $open(['verify_peer_name' => false, 'capture_peer_cert' => true]);
        if (!$s) {
            return ['cert', []];
        }
        fclose($s);
        $x = openssl_x509_parse(stream_context_get_params($ctx)['options']['ssl']['peer_certificate']);
        preg_match_all('/DNS:([^\s,]+)/', $x['extensions']['subjectAltName'] ?? '', $m);
        $names = array_unique([...(array) ($x['subject']['CN'] ?? []), ...$m[1]]);
        $names = array_filter($names, fn($n) => $n !== '' && !str_contains($n, '*'));
        return ['cert', array_slice(array_values($names), 0, 8)];
    }

    /**
     * Checks both servers, then stores the account.
     * $ms: tokens from a Microsoft sign-in, which take the place of a password.
     */
    public static function save(array $in, ?int $id = null, ?string $ms = null): array
    {
        $old = $id ? self::get($id) : null;
        $email = strtolower(trim((string) ($in['email'] ?? $old['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AppError('email_invalid');
        }
        if (Db::val('SELECT 1 FROM accounts WHERE email=? AND id<>?', [$email, (int) $id])) {
            throw new AppError('account_exists', $email);
        }
        $auth = $ms !== null ? 'microsoft' : ($old['auth'] ?? 'password');
        $pass = $ms ?? ($auth === 'password' ? (string) ($in['password'] ?? '') : '');
        if ($pass === '') {
            $pass = $old ? Crypto::decrypt($old['password_enc']) : throw new AppError('password_needed');
        }
        $row = [
            'email' => $email,
            'name' => trim((string) ($in['name'] ?? $old['name'] ?? '')),
            'username' => trim((string) ($in['username'] ?? $old['username'] ?? '')) ?: $email,
            'auth' => $auth,
            'verify_cert' => (int) (bool) ($in['verify_cert'] ?? $old['verify_cert'] ?? true),
        ];
        if ($auth === 'microsoft' && $ms === null) {
            $in = array_intersect_key($in, ['color' => 1, 'signature' => 1]); // the rest is Microsoft's to say
            $row['username'] = $old['username'];
            $row['verify_cert'] = $old['verify_cert'];
        }
        foreach (['imap', 'smtp'] as $p) {
            $row["{$p}_host"] = strtolower(trim((string) ($in["{$p}_host"] ?? $old["{$p}_host"] ?? '')));
            $row["{$p}_port"] = (int) ($in["{$p}_port"] ?? $old["{$p}_port"] ?? 0);
            $sec = (string) ($in["{$p}_secure"] ?? $old["{$p}_secure"] ?? 'ssl');
            $row["{$p}_secure"] = in_array($sec, ['ssl', 'tls', 'none'], true) ? $sec : 'ssl';
            if (!preg_match('/^[a-z0-9.\-:\[\]]+$/', $row["{$p}_host"]) || $row["{$p}_port"] < 1 || $row["{$p}_port"] > 65535) {
                throw new AppError('server_invalid', $p);
            }
        }
        if (preg_match('/^#[0-9a-f]{6}$/i', (string) ($in['color'] ?? ''))) {
            $row['color'] = $in['color'];
        } elseif (!$old) {
            $row['color'] = self::COLORS[(int) Db::val('SELECT COUNT(*) FROM accounts') % count(self::COLORS)];
        }
        if (array_key_exists('signature', $in)) {
            $row['signature'] = (string) $in['signature'];
        }

        if ($row['imap_host'] === Imap::GMAIL && preg_match('/^[a-z]{16}$/i', $bare = preg_replace('/\s+/u', '', $pass) ?? '')) {
            $pass = $bare; // Google shows App Passwords in four groups; the spaces are only for reading
        }

        $warning = null;
        $touched = !$old || $ms !== null || ($in['password'] ?? '') !== '' || array_filter(
            ['username', 'verify_cert', 'imap_host', 'imap_port', 'imap_secure', 'smtp_host', 'smtp_port', 'smtp_secure'],
            fn($k) => (string) $row[$k] !== (string) $old[$k]
        );
        if ($touched) {
            $row['password_enc'] = Crypto::encrypt($pass);
            Sync::close(Imap::forAccount($row));
            if (empty($in['skip_smtp'])) {
                try {
                    self::testSmtp($row);
                } catch (AppError $e) {
                    if ($ms === null) {
                        throw $e;
                    }
                    $warning = $e->key; // the sign-in cannot be replayed, so keep the account for reading
                }
            }
            $row['sync_error'] = '';
        }

        if ($id) {
            // A different mailbox behind the same account invalidates everything cached for it.
            if ($row['imap_host'] !== $old['imap_host'] || $row['username'] !== $old['username']) {
                foreach (['folders', 'thread_refs', 'threads'] as $t) {
                    Db::exec("DELETE FROM $t WHERE account_id=?", [$id]);
                }
                $row['folders_at'] = 0;
            }
            Db::update('accounts', $id, $row);
        } else {
            $id = Db::insert('accounts', $row + ['created_at' => time(), 'position' => (int) Db::val('SELECT COALESCE(MAX(position),0)+1 FROM accounts')]);
        }
        return self::publicView(self::get($id)) + ($warning ? ['warning' => $warning] : []);
    }

    /** Forgets the account here. Nothing on the mail server is touched. */
    public static function delete(int $id): void
    {
        self::get($id);
        Db::exec('DELETE FROM accounts WHERE id=?', [$id]);
    }

    /** A PHPMailer wired to the account's outgoing server. */
    public static function smtp(array $acc): PHPMailer
    {
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $acc['smtp_host'];
        $m->Port = (int) $acc['smtp_port'];
        $m->SMTPSecure = match ($acc['smtp_secure']) {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            default => '',
        };
        $m->SMTPAutoTLS = $acc['smtp_secure'] !== 'none';
        $m->SMTPAuth = true;
        $m->Username = $acc['username'];
        if ($acc['auth'] === 'microsoft') {
            $m->AuthType = 'XOAUTH2';
            $m->setOAuth(new class($acc) implements \PHPMailer\PHPMailer\OAuthTokenProvider {
                public function __construct(private array $acc)
                {
                }

                public function getOauth64(): string
                {
                    return (new \Horde_Imap_Client_Password_Xoauth2($this->acc['username'], Microsoft::token($this->acc)))->getPassword();
                }
            });
        } else {
            $m->Password = Crypto::decrypt($acc['password_enc']);
        }
        $m->Timeout = 25;
        $m->SMTPOptions = ['ssl' => Imap::tlsOptions($acc['smtp_host'], (bool) $acc['verify_cert'])];
        $m->Hostname = substr(strrchr($acc['email'], '@'), 1);
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->Encoding = PHPMailer::ENCODING_BASE64;
        $m->XMailer = ' ';
        return $m;
    }

    private static function testSmtp(array $row): void
    {
        if (Mailer::$deliver) {
            return; // tests never reach a real server
        }
        $m = self::smtp($row);
        try {
            $m->smtpConnect();
            $m->smtpClose();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            throw self::smtpError($e, $m);
        }
    }

    public static function smtpError(\Throwable $e, PHPMailer $m): AppError
    {
        for ($p = $e->getPrevious(); $p; $p = $p->getPrevious()) {
            if ($p instanceof AppError) {
                return $p; // the token could not be renewed
            }
        }
        $err = $m->getSMTPInstance()->getError();
        $detail = trim(strip_tags($e->getMessage()) . ' ' . ($err['detail'] ?? '') . ' ' . ($err['smtp_code'] ?? ''));
        error_log("SMTP: $detail");
        return new AppError(match (true) {
            str_contains($detail, 'SmtpClientAuthentication is disabled') => 'ms_smtp_off',
            (bool) preg_match('/authenticat/i', $detail) => 'smtp_auth',
            (bool) preg_match('/certificate/i', $detail) => 'smtp_cert',
            (bool) preg_match('/connect/i', $detail) => 'smtp_connect',
            default => 'smtp_error',
        }, mb_substr($detail, 0, 400), 502);
    }
}
