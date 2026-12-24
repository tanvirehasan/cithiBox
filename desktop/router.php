<?php
// Every request of the desktop app comes through here, see server.js.
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    exit(1);
}
$secret = (string) getenv('CB_SECRET');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_CITHIBOX_APP'] ?? ''))) {
    http_response_code(403);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!in_array($path, ['/', '/index.php', '/api.php'], true)) {
    if (is_string($path) && !str_ends_with($path, '.php') && is_file(dirname(__DIR__) . '/public' . rawurldecode($path))) {
        return false;
    }
    http_response_code(404);
    exit;
}
// Whoever is signed in to Windows is the owner. Auth asks for no password then.
define('CB_DESKTOP', true);
define('CB_STORAGE', str_replace('\\', '/', (string) getenv('CB_DATA')));
define('CB_CONFIG', __DIR__ . '/config.php');
require dirname(__DIR__) . '/public' . ($path === '/api.php' ? '/api.php' : '/index.php');
