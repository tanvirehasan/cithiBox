<?php
// The whole app on made-up mail: nothing is fetched, nothing is sent.
//   php -S 127.0.0.1:8099 -t public tests/demo.php
// Sign in with the password demo1234.
// Uses its own database (cithibox_demo) and a folder in the system temp directory.
declare(strict_types=1);

namespace CithiBox;

if (PHP_SAPI !== 'cli-server') {
    exit(1);
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!in_array($path, ['/', '/index.php', '/api.php'], true)) {
    if (is_file(dirname(__DIR__) . '/public' . $path)) {
        return false;
    }
    http_response_code(404); // the built-in server would otherwise fall back to index.php
    exit;
}
$dir = sys_get_temp_dir() . '/cithibox_demo';
@mkdir($dir);
$cfg = require dirname(__DIR__) . (is_file(dirname(__DIR__) . '/config.php') ? '/config.php' : '/config.sample.php');
$cfg['db']['name'] = 'cithibox_demo';
file_put_contents("$dir/config.php", '<?php return ' . var_export($cfg, true) . ';');
define('CB_STORAGE', $dir);
define('CB_CONFIG', "$dir/config.php");
require_once dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/FakeImap.php';
require __DIR__ . '/FakeGmail.php';
require __DIR__ . '/fixtures.php';

/** Mailboxes live in a file between requests. */
$open = function (string $user) use ($dir): \FakeImap {
    static $live = [];
    if (!isset($live[$user])) {
        $file = "$dir/" . md5($user) . '.box';
        if (is_file($file)) {
            $live[$user] = str_ends_with($user, '@gmail.com') ? new \FakeGmail() : new \FakeImap();
            $live[$user]->boxes = unserialize((string) file_get_contents($file), ['allowed_classes' => false]);
        } else {
            $live[$user] = match (true) {
                str_ends_with($user, '@gmail.com') => \cb_mailbox_gmail($user),
                str_ends_with($user, '@outlook.com') => \cb_mailbox_outlook($user),
                str_starts_with($user, 'info') => \cb_mailbox_info(),
                default => \cb_mailbox(),
            };
        }
        register_shutdown_function(fn() => file_put_contents($file, serialize($live[$user]->boxes)));
    }
    return $live[$user];
};
Imap::$connector = $open;
Microsoft::$http = \cb_microsoft(...);
Mailer::$deliver = function ($m) {
    foreach ($m->getAllRecipientAddresses() as $to => $_) {
        if (str_contains((string) $to, 'fail@')) {
            throw new \PHPMailer\PHPMailer\Exception('550 No such user here');
        }
    }
};
if (!Db::val('SELECT COUNT(*) FROM accounts') && !Settings::get('password_hash')) {
    foreach (['tanvir@cithi.test' => '#0b57d0', 'info@cithi.test' => '#b06000'] as $e => $c) {
        Db::insert('accounts', ['email' => $e, 'name' => 'Tanvir', 'color' => $c, 'username' => $e, 'password_enc' => Crypto::encrypt('demo'), 'imap_host' => 'demo', 'smtp_host' => 'demo', 'signature' => 'Tanvir<br>cithiBox', 'created_at' => time()]);
    }
}
if (!Auth::isSetUp()) {
    Auth::setPassword('demo1234');
}
require dirname(__DIR__) . '/public' . ($path === '/api.php' ? '/api.php' : '/index.php');
