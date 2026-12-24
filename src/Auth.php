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
     * On a public server anyone could reach the first screen before the owner
     * does. There, choosing the password also takes a code that only someone
     * with access to the server's files can read.
     */
    public static function needsSetupCode(): bool
    {
        $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        // A proxy on the same machine makes every visitor look local, so a forwarded request never counts as local.
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $h) {
            if (!empty($_SERVER[$h])) {
                $local = false;
            }
        }
        return !$local && !self::isSetUp();
    }

    /** Called when the first screen is shown, so the code is waiting on disk by the time the owner looks for it. */
    public static function prepareSetup(): void
    {
        if (self::needsSetupCode()) {
            self::setupCode();
        }
    }

    /** storage/setup-code.php, made on first use. A PHP file, so that a misconfigured server runs it instead of showing it. */
    private static function setupCode(): string
    {
        $file = CB_STORAGE . '/setup-code.php';
        if (!is_file($file)) {
            $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $code = '';
            for ($i = 0; $i < 12; $i++) {
                $code .= $abc[random_int(0, 31)];
            }
            $fh = @fopen($file, 'x');
            if ($fh) {
                fwrite($fh, "<?php\n// cithiBox setup code. Type it on the first screen, together with your new password.\n// This file is deleted once the password is set.\n//\n// SETUP CODE:  " . implode('-', str_split($code, 4)) . "\n\nreturn '$code';\n");
                fclose($fh);
                @chmod($file, 0600);
            }
            if (!is_file($file)) {
                throw new AppError('server', 'storage is not writable', 500);
            }
        }
        return (string) (require $file);
    }

    public static function setUp(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code = ''): void
    {
        if (self::isSetUp()) {
            throw new AppError('already_set_up', '', 403);
        }
        if (self::needsSetupCode()) {
            self::attempt();
            if (!hash_equals(self::setupCode(), strtoupper(preg_replace('/[^a-z0-9]/i', '', $code)))) {
                throw new AppError('setup_code', '', 403);
            }
        }
        self::storePassword($password);
        self::forgive();
        @unlink(CB_STORAGE . '/setup-code.php');
        self::grant();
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
