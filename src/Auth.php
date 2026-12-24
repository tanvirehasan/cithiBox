<?php
declare(strict_types=1);

namespace CithiBox;

/** One owner, one password. It guards every mailbox connected to this install. */
final class Auth
{
    private const LIFETIME = 60 * 60 * 24 * 30;
    private const MAX_FAILS = 8;
    private const LOCK_SECONDS = 600;

    public static function start(): void
    {
        $https = self::https();
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000');
        }
        session_save_path(CB_STORAGE . '/sessions');
        ini_set('session.gc_maxlifetime', (string) self::LIFETIME);
        ini_set('session.gc_probability', '1'); // some systems leave clean-up to a cron job that never sees this folder
        ini_set('session.gc_divisor', '1000');
        ini_set('session.use_strict_mode', '1');
        session_name('cithibox');
        session_set_cookie_params([
            'lifetime' => self::LIFETIME,
            'path' => self::basePath(),
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    }

    /** Also true behind a proxy that ends HTTPS itself. Believing its header can only make the cookie stricter. */
    private static function https(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"https"');
    }

    /** The app may be reached as /cithiBox/ (rewritten) or /cithiBox/public/. */
    private static function basePath(): string
    {
        $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
        return rtrim(preg_replace('~/public$~', '', $dir), '/') . '/';
    }

    public static function isSetUp(): bool
    {
        return Settings::get('password_hash') !== null;
    }

    public static function check(): bool
    {
        return ($_SESSION['auth'] ?? null) !== null && $_SESSION['auth'] === Settings::get('auth_epoch');
    }

    public static function csrf(): string
    {
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
            throw new AppError('csrf', '', 419);
        }
    }

    /**
     * Only bin/password.php calls this: the password is chosen on the server,
     * so nobody can claim a fresh install from the web. Signs out every
     * browser and lifts every lock-out.
     */
    public static function setPassword(#[\SensitiveParameter] string $password): void
    {
        self::storePassword($password);
        Db::exec('DELETE FROM login_fails');
    }

    public static function login(#[\SensitiveParameter] string $password): void
    {
        self::attempt();
        if (!password_verify($password, (string) Settings::get('password_hash', ''))) {
            throw new AppError('login_bad', '', 401);
        }
        self::forgive();
        self::grant();
    }

    /**
     * Counts this try before looking at it, in a single statement, so tries
     * sent in parallel cannot share one count. Counting is per address:
     * one count for everybody would let anyone keep the owner out.
     */
    private static function attempt(): void
    {
        $now = time();
        Db::exec('DELETE FROM login_fails WHERE t < ?', [$now - self::LOCK_SECONDS]);
        Db::exec('INSERT INTO login_fails (client, n, t) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE n = n + 1, t = VALUES(t)', [self::client(), $now]);
        if ((int) Db::val('SELECT n FROM login_fails WHERE client=?', [self::client()]) > self::MAX_FAILS) {
            throw new AppError('login_locked', (string) intdiv(self::LOCK_SECONDS, 60), 429);
        }
    }

    private static function forgive(): void
    {
        Db::exec('DELETE FROM login_fails WHERE client=?', [self::client()]);
    }

    /** Who is trying, as a hash. An IPv6 user usually holds a whole /64, so that counts as one. */
    private static function client(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (str_contains($ip, ':') && ($bin = @inet_pton($ip)) !== false) {
            $ip = bin2hex(substr($bin, 0, 8));
        }
        return substr(hash('sha256', $ip), 0, 16);
    }

    public static function changePassword(#[\SensitiveParameter] string $old, #[\SensitiveParameter] string $new): void
    {
        if (!password_verify($old, (string) Settings::get('password_hash', ''))) {
            throw new AppError('login_bad');
        }
        self::storePassword($new);
        self::grant();
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    private static function storePassword(#[\SensitiveParameter] string $password): void
    {
        if (mb_strlen($password) < 8) {
            throw new AppError('password_short');
        }
        Settings::set('password_hash', password_hash($password, PASSWORD_DEFAULT));
        Settings::set('auth_epoch', bin2hex(random_bytes(12))); // signs out every other session
    }

    private static function grant(): void
    {
        session_regenerate_id(true);
        $_SESSION['auth'] = Settings::get('auth_epoch');
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}
