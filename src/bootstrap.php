<?php
declare(strict_types=1);

namespace CithiBox;

define('CB_ROOT', dirname(__DIR__));
defined('CB_STORAGE') || define('CB_STORAGE', CB_ROOT . '/storage');
defined('CB_CONFIG') || define('CB_CONFIG', CB_ROOT . (is_file(CB_ROOT . '/config.php') ? '/config.php' : '/config.sample.php'));

array_map(fn($d) => is_dir(CB_STORAGE . "/$d") || @mkdir(CB_STORAGE . "/$d", 0700, true), ['logs', 'uploads', 'sessions']);

// The IMAP library still triggers PHP 8 deprecation notices; they are not ours to act on.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', CB_STORAGE . '/logs/app.log');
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
    $cfg ??= require CB_CONFIG;
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

date_default_timezone_set(config('timezone', 'Asia/Dhaka'));
Schema::ensure();
