<?php
declare(strict_types=1);

namespace CithiBox;

/** Maps ?a=<action> to the code that does it. */
final class Api
{
    /** Actions that work before signing in. */
    private const OPEN = ['boot', 'setup', 'login', 'passkey_login_start', 'passkey_login'];
    /** Everything else changes something and must be a POST with a CSRF token. */
    private const READS = ['boot', 'state', 'list', 'thread', 'bodies', 'contacts', 'att', 'upl', 'raw'];
    /** Safe to open inside the browser; anything else is downloaded. */
    private const VIEWABLE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'application/pdf', 'text/plain'];

    public static function run(): void
    {
        $a = (string) ($_GET['a'] ?? '');
        try {
            Auth::start();
            if (!in_array($a, self::READS, true)) {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    throw new AppError('bad_request', $a, 405);
                }
                Auth::checkCsrf();
            }
            if (!in_array($a, self::OPEN, true) && !Auth::check()) {
                throw new AppError('auth', '', 401);
            }
            $in = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode((string) file_get_contents('php://input'), true) ?: []) : $_GET;
            if (!in_array($a, ['setup', 'login', 'logout', 'password', 'passkey_login_start', 'passkey_login', 'passkey_add_start', 'passkey_add', 'passkey_delete', 'ms_start', 'ms_finish'], true)) {
                session_write_close(); // otherwise a long sync would block every other request
            }
            set_time_limit(180);
            $out = self::dispatch($a, $in);
            if ($out !== null) {
                self::json($out);
            }
        } catch (AppError $e) {
            self::json(['error' => $e->key, 'detail' => $e->detail] + $e->extra, $e->status);
        } catch (\Throwable $e) {
            error_log((string) $e);
            self::json(['error' => 'server', 'detail' => ''], 500);
        }
    }

    private static function dispatch(string $a, array $in): ?array
    {
        $id = (int) ($in['id'] ?? 0);
        switch ($a) {
            case 'boot':
                return self::boot();
            case 'setup':
                Auth::setUp((string) ($in['password'] ?? ''), (string) ($in['key'] ?? ''));
                return self::boot();
            case 'login':
                Auth::login((string) ($in['password'] ?? ''));
                return self::boot();
            case 'logout':
                Auth::logout();
                return ['ok' => true];
            case 'password':
                Auth::changePassword((string) ($in['old'] ?? ''), (string) ($in['new'] ?? ''));
                return self::boot();
            case 'passkey_login_start':
                return Passkeys::startLogin();
            case 'passkey_login':
                Auth::passkeyLogin($in);
                return self::boot();
            case 'passkey_add_start':
                Auth::confirm((string) ($in['password'] ?? ''));
                return Passkeys::startAdd();
            case 'passkey_add':
                Passkeys::add($in);
                return self::boot();
            case 'passkey_delete':
                Auth::removePasskey($id);
                return self::boot();
            case 'settings':
                return ['settings' => Settings::saveUser($in)];

            case 'detect':
                return Accounts::detect(strtolower(trim((string) ($in['email'] ?? ''))), !empty($in['gmail']));
            case 'account':
                return ['account' => Accounts::save($in, $id ?: null)];
            case 'ms_setup':
                return ['ms' => Microsoft::configure((string) ($in['client_id'] ?? ''), (string) ($in['redirect'] ?? ''))];
            case 'ms_start':
                return Microsoft::start(strtolower(trim((string) ($in['email'] ?? ''))));
            case 'ms_finish':
                return ['account' => Microsoft::finish($in, $id ?: null)];
            case 'account_delete':
                Accounts::delete($id);
                return ['ok' => true];

            case 'state':
                return ['accounts' => Messages::state()];
            case 'sync':
                return Sync::account(Accounts::get($id), 8.0, !empty($in['force']));
            case 'list':
                return Messages::list($in);
            case 'thread':
                return Messages::thread($id, (int) ($in['via'] ?? 0));
            case 'bodies':
                return ['bodies' => (object) Messages::bodies(explode(',', (string) ($in['ids'] ?? '')))];
            case 'act':
                return Messages::act((string) ($in['op'] ?? ''), (array) ($in['ids'] ?? []), $in);
            case 'empty':
                Messages::emptyRole((string) ($in['role'] ?? ''), (int) ($in['account'] ?? 0));
                return ['ok' => true];
            case 'trust':
                Contacts::trust((string) ($in['email'] ?? ''));
                return ['ok' => true];
            case 'contacts':
                return ['contacts' => Contacts::suggest(trim((string) ($in['q'] ?? '')))];

            case 'prepare':
                return Mailer::prepare((string) ($in['mode'] ?? ''), $id);
            case 'upload':
                Mailer::cleanUploads();
                return Mailer::upload($_FILES['file'] ?? []);
            case 'draft':
                return Mailer::saveDraft($in);
            case 'discard':
                Mailer::discard($id);
                return ['ok' => true];
            case 'send':
                return Mailer::send($in);

            case 'att':
                $f = Messages::withImap($id, fn($imap, $path, $uid) => Body::file($imap, $path, $uid, (string) ($in['part'] ?? '')));
                self::file($f['name'], $f['mime'], $f['data'], !empty($in['dl']));
                return null;
            case 'upl':
                $u = Mailer::uploadInfo((string) ($in['t'] ?? ''));
                self::file($u['name'], $u['mime'], (string) file_get_contents($u['path']), !empty($in['dl']));
                return null;
            case 'raw':
                $raw = Messages::withImap($id, function ($imap, $path, $uid) {
                    $q = new \Horde_Imap_Client_Fetch_Query();
                    $q->fullText(['peek' => true]);
                    return (string) $imap->fetch($path, $q, ['ids' => Imap::ids([$uid])])->first()?->getFullMsg();
                });
                self::file("message-$id.eml", 'text/plain', $raw, !empty($in['dl']));
                return null;
        }
        throw new AppError('bad_request', $a, 404);
    }

    public static function boot(): array
    {
        $ok = Auth::check();
        return [
            'setup' => Auth::setupState(), // what the first screen offers, see Auth::setupState()
            'passkey' => Passkeys::any(), // offer it on the sign-in screen
            'passkeys' => $ok ? Passkeys::all() : [],
            'probe' => self::probe(),
            'auth' => $ok,
            'desktop' => Auth::desktop(),
            'csrf' => Auth::csrf(),
            'settings' => $ok ? Settings::user() : ['lang' => Settings::user()['lang']],
            'accounts' => $ok ? Messages::state() : [],
            'ms' => $ok ? Microsoft::app() : null,
            'max_mb' => (int) config('max_attachment_mb', 25),
        ];
    }

    /** If storage/ lies inside the web root, the address its probe file would have. The browser tries it, see main.js. */
    public static function probe(): ?string
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $dir = realpath(CB_STORAGE);
        if (!$root || !$dir) {
            return null;
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $dir = str_replace('\\', '/', $dir);
        if (strncasecmp($dir, "$root/", strlen($root) + 1) !== 0) {
            return null;
        }
        return implode('/', array_map('rawurlencode', explode('/', substr($dir, strlen($root))))) . '/probe.txt';
    }

    private static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Attachments come from strangers but are served from our own origin, so
     * nothing that could run script is ever handed over as viewable.
     */
    private static function file(string $name, string $mime, string $data, bool $download): void
    {
        $mime = strtolower($mime);
        $view = !$download && in_array($mime, self::VIEWABLE, true);
        header('Content-Type: ' . ($view ? ($mime === 'text/plain' ? 'text/plain; charset=utf-8' : $mime) : 'application/octet-stream'));
        header('Content-Disposition: ' . ($view ? 'inline' : 'attachment') . "; filename=\"" . preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
        header('Content-Length: ' . strlen($data));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'");
        header('Cache-Control: private, max-age=86400');
        echo $data;
    }
}
