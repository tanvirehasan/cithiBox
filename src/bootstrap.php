<?php
declare(strict_types=1);

namespace CithiBox;

define('CB_ROOT', dirname(__DIR__));
defined('CB_STORAGE') || define('CB_STORAGE', CB_ROOT . '/storage');
defined('CB_CONFIG') || define('CB_CONFIG', CB_ROOT . (is_file(CB_ROOT . '/config.php') ? '/config.php' : '/config.sample.php'));

// Should the web server ever show this folder, an empty page stands where a list of
// session files would be, and probe.txt lets the app notice (Api::probe, main.js).
array_map(function ($d) {
    $p = CB_STORAGE . $d;
    is_dir($p) || @mkdir($p, 0700, true);
    is_file("$p/index.html") || @file_put_contents("$p/index.html", '');
}, ['', '/logs', '/uploads', '/sessions', '/locks']);
is_file(CB_STORAGE . '/probe.txt') || @file_put_contents(CB_STORAGE . '/probe.txt', "cithibox-probe\nIf you can read this in a browser, the web server shows cithiBox's private files to anyone.\n");

// The IMAP library still triggers PHP 8 deprecation notices; they are not ours to act on.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', CB_STORAGE . '/logs/app.log');
ini_set('zend.exception_ignore_args', '1'); // stack traces in the log would otherwise quote passwords
mb_internal_encoding('UTF-8');

require CB_ROOT . '/vendor/autoload.php';

/** Errors the user can do something about. The front end translates $key. */
final class AppError extends \RuntimeException
{
    public function __construct(public readonly string $key, public readonly string $detail = '', public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($key . ($detail !== '' ? ": $detail" : ''));
    }
}

function config(?string $key = null, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null && function_exists('opcache_invalidate')) {
        @opcache_invalidate(CB_CONFIG); // hosts that never recheck cached files would miss an edited config.php (a new setup key)
    }
    $cfg ??= require CB_CONFIG;
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

date_default_timezone_set(config('timezone', 'Asia/Dhaka'));
Schema::ensure();
