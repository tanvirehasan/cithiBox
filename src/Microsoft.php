<?php
declare(strict_types=1);

namespace CithiBox;

/**
 * Outlook.com and Microsoft 365 no longer take passwords from mail apps. The
 * owner registers cithiBox with Microsoft once and then signs in on Microsoft's
 * own page. What we keep is a token, never the password.
 *
 * This is the authorization code flow with PKCE for a public client, so there
 * is no client secret to look after.
 */
final class Microsoft
{
    public const IMAP = 'outlook.office365.com';

    private const LOGIN = 'https://login.microsoftonline.com/';
    private const SCOPE = 'openid email profile offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send';
    /** The tenant Microsoft files every personal account under. */
    private const PERSONAL_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    /** Tests answer token requests here: fn(string $url, array $form): string */
    public static ?\Closure $http = null;

    /** @return array{client_id:string,redirect:string} our registration with Microsoft */
    public static function app(): array
    {
        return Settings::get('microsoft', ['client_id' => '', 'redirect' => '']);
    }

    public static function configure(string $clientId, string $redirect): array
    {
        $clientId = strtolower(trim($clientId));
        if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $clientId)) {
            throw new AppError('ms_app_id');
        }
        // Microsoft's own rule: https, or plain http on localhost only.
        if (!preg_match('~^(https://[^/?#\s]+|http://localhost(:\d+)?)/([^?#\s]*/)?oauth\.html$~', $redirect)) {
            throw new AppError('ms_redirect');
        }
        Settings::set('microsoft', ['client_id' => $clientId, 'redirect' => $redirect]);
        return self::app();
    }

    /** Is this mailbox at Microsoft, going by the address? @return string|null personal, work or null */
    public static function hosts(string $domain, array $mx): ?string
    {
        $first = strtolower($mx[0]['target'] ?? '');
        return match (true) {
            in_array($domain, ['outlook.com', 'hotmail.com', 'live.com', 'msn.com'], true), str_ends_with($first, '.olc.protection.outlook.com') => 'personal',
            str_ends_with($first, '.mail.protection.outlook.com'), str_ends_with($first, '.mx.microsoft') => 'work',
            default => null,
        };
    }

    public static function servers(bool $personal): array
    {
        return [
            'imap_host' => self::IMAP, 'imap_port' => 993, 'imap_secure' => 'ssl',
            'smtp_host' => $personal ? 'smtp-mail.outlook.com' : 'smtp.office365.com', 'smtp_port' => 587, 'smtp_secure' => 'tls',
        ];
    }

    /** Where to send the browser. The answer comes back to public/oauth.html. */
    public static function start(string $email): array
    {
        $app = self::app();
        if ($app['client_id'] === '') {
            throw new AppError('ms_app_id');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AppError('email_invalid');
        }
        $domain = strtolower(substr(strrchr($email, '@'), 1));
        $tenant = preg_match('/^(outlook|hotmail|live|msn)\.[a-z.]{2,6}$/', $domain) ? 'consumers' : 'common';
        $s = $_SESSION['ms'] = ['state' => bin2hex(random_bytes(16)), 'verifier' => bin2hex(random_bytes(32)), 'tenant' => $tenant, 't' => time()];
        return ['state' => $s['state'], 'url' => self::LOGIN . "$tenant/oauth2/v2.0/authorize?" . http_build_query([
            'client_id' => $app['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $app['redirect'],
            'response_mode' => 'fragment', // keeps the code out of the web server's log
            'scope' => self::SCOPE,
            'state' => $s['state'],
            'code_challenge' => self::base64url(hash('sha256', $s['verifier'], true)),
            'code_challenge_method' => 'S256',
            'login_hint' => $email,
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986)];
    }

    /** Trades the code for tokens and stores the account of whoever signed in. */
    public static function finish(array $in, ?int $id): array
    {
        $s = $_SESSION['ms'] ?? null;
        unset($_SESSION['ms']);
        session_write_close();
        if (!$s || !hash_equals($s['state'], (string) ($in['state'] ?? '')) || time() - $s['t'] > 1800) {
            throw new AppError('ms_expired');
        }
        $app = self::app();
        $r = self::request($s['tenant'], $app['client_id'], [
            'grant_type' => 'authorization_code',
            'code' => (string) ($in['code'] ?? ''),
            'redirect_uri' => $app['redirect'],
            'code_verifier' => $s['verifier'],
        ]);
        // Came straight from Microsoft over TLS, so the signature adds nothing here.
        $who = json_decode((string) base64_decode(strtr(explode('.', $r['id_token'] ?? '')[1] ?? '', '-_', '+/')), true) ?: [];
        $login = strtolower((string) ($who['preferred_username'] ?? $who['email'] ?? ''));
        $email = strtolower((string) ($who['email'] ?? $login));
        if (empty($r['refresh_token']) || !filter_var($login, FILTER_VALIDATE_EMAIL) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AppError('ms_error', 'incomplete answer');
        }

        if ($id) {
            if (strtolower(Accounts::get($id)['username']) !== $login) {
                throw new AppError('ms_wrong_account', $login);
            }
        } else {
            $id = (int) Db::val("SELECT id FROM accounts WHERE email=? AND auth='microsoft'", [$email]) ?: null;
        }
        $personal = ($who['tid'] ?? '') === self::PERSONAL_TENANT;
        $row = ['email' => $email, 'username' => $login] + self::servers($personal);
        if (!$id) {
            $row['name'] = trim((string) ($in['name'] ?? '')) ?: (string) ($who['name'] ?? '');
        }
        return Accounts::save($row, $id, self::pack($r, $app['client_id'], $personal ? 'consumers' : 'common'));
    }

    /** A working access token for this account, renewed when it is about to run out. */
    public static function token(array $acc): string
    {
        $t = self::unpack($acc);
        if ($t['exp'] - 300 > time()) {
            return $t['access'];
        }
        // Renewing may replace the refresh token as well, so only one request at a time may do it.
        $lock = config('db')['name'] . "_token_{$acc['id']}";
        if (!Db::val('SELECT GET_LOCK(?, 30)', [$lock])) {
            throw new AppError('busy', '', 503);
        }
        try {
            $t = self::unpack(Accounts::get((int) $acc['id']));
            if ($t['exp'] - 300 > time()) {
                return $t['access'];
            }
            $r = self::request($t['tenant'], $t['client'], ['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh'], 'scope' => self::SCOPE]);
            Db::update('accounts', (int) $acc['id'], ['password_enc' => Crypto::encrypt(self::pack($r + ['refresh_token' => $t['refresh']], $t['client'], $t['tenant']))]);
            return $r['access_token'];
        } finally {
            Db::val('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** Stored, encrypted, where other accounts keep their password. */
    private static function pack(array $r, string $client, string $tenant): string
    {
        return json_encode(['client' => $client, 'tenant' => $tenant, 'refresh' => $r['refresh_token'], 'access' => $r['access_token'], 'exp' => time() + (int) ($r['expires_in'] ?? 0)]);
    }

    private static function unpack(array $acc): array
    {
        return json_decode(Crypto::decrypt($acc['password_enc']), true) ?: throw new AppError('ms_signin', '', 502);
    }

    private static function request(string $tenant, string $client, array $form): array
    {
        $url = self::LOGIN . "$tenant/oauth2/v2.0/token";
        $form += ['client_id' => $client];
        $d = json_decode(self::$http ? (self::$http)($url, $form) : self::post($url, $form), true);
        if (!empty($d['access_token'])) {
            return $d;
        }
        if (!is_array($d)) {
            throw new AppError('ms_unreachable', '', 502);
        }
        $why = trim(preg_replace('/\s*Trace ID:.*/s', '', (string) ($d['error_description'] ?? $d['error'] ?? '')));
        error_log("Microsoft: $why");
        throw new AppError(match (true) {
            str_contains($why, 'AADSTS7000218') => 'ms_app_type', // registered as a web app, which needs a secret
            $form['grant_type'] === 'refresh_token' && in_array($d['error'] ?? '', ['invalid_grant', 'interaction_required'], true) => 'ms_signin',
            default => 'ms_error',
        }, mb_substr($why, 0, 400), 502);
    }

    private static function post(string $url, array $form): string
    {
        $r = @file_get_contents($url, false, stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json",
                'content' => http_build_query($form, '', '&'),
                'timeout' => 20,
                'ignore_errors' => true, // the reason for a refusal is in the body
                'follow_location' => 0,
            ],
            'ssl' => Imap::tlsOptions((string) parse_url($url, PHP_URL_HOST), true),
        ]));
        if ($r === false) {
            throw new AppError('ms_unreachable', '', 502);
        }
        return $r;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
