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
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
        session_save_path(CB_STORAGE . '/sessions');
        ini_set('session.gc_maxlifetime', (string) self::LIFETIME);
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

    public static function setUp(string $password): void
    {
        if (self::isSetUp()) {
            throw new AppError('already_set_up', '', 403);
        }
        self::storePassword($password);
        self::grant();
    }

    public static function login(string $password): void
    {
        $f = Settings::get('login_fails', ['n' => 0, 't' => 0]);
        if ($f['n'] >= self::MAX_FAILS && time() - $f['t'] < self::LOCK_SECONDS) {
            throw new AppError('login_locked', (string) ceil((self::LOCK_SECONDS - (time() - $f['t'])) / 60), 429);
        }
        if (!password_verify($password, (string) Settings::get('password_hash', ''))) {
            $n = time() - $f['t'] < self::LOCK_SECONDS ? $f['n'] + 1 : 1;
            Settings::set('login_fails', ['n' => $n, 't' => time()]);
            throw new AppError('login_bad', '', 401);
        }
        Settings::set('login_fails', ['n' => 0, 't' => 0]);
        self::grant();
    }

    public static function changePassword(string $old, string $new): void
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

    private static function storePassword(string $password): void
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
