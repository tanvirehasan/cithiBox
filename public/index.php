<?php
declare(strict_types=1);

namespace CithiBox;

try {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    Auth::start();
    $boot = Api::boot();
    session_write_close();
} catch (AppError $e) {
    http_response_code($e->status);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><meta charset="utf-8"><title>cithiBox</title><body style="font:16px/1.6 sans-serif;max-width:34rem;margin:12vh auto;padding:0 1rem">'
        . '<h1 style="font-size:1.3rem">ডাটাবেসে সংযোগ হচ্ছে না</h1><p>XAMPP Control Panel থেকে MySQL চালু করুন, তারপর পাতাটি রিলোড করুন। MySQL-এর পাসওয়ার্ড থাকলে <code>config.php</code> ফাইলে লিখুন।</p>'
        . '<p lang="en">cithiBox cannot reach MySQL. Start it in the XAMPP Control Panel and reload, or set the password in <code>config.php</code>.</p>');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
// No inline scripts anywhere: even if hostile mail slipped past the sanitizer it could not run.
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https: http:; font-src 'self'; connect-src 'self'; frame-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
$lang = $boot['settings']['lang'];
?>
<!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#eef3ef">
<title>cithiBox</title>
<link rel="icon" href="assets/logo.svg" type="image/svg+xml">
<link rel="preload" href="assets/fonts/anek-bangla-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/css/app.css">
<script type="module" src="assets/js/main.js"></script>
</head>
<body>
<div id="app"></div>
<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</body>
</html>
