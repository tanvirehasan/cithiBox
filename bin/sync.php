<?php
// Keeps every mailbox up to date without the browser being open.
// Schedule it: php d:\xampp\htdocs\cithiBox\bin\sync.php
declare(strict_types=1);

namespace CithiBox;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/src/bootstrap.php';

$failed = 0;
foreach (Accounts::all() as $acc) {
    try {
        do {
            $r = Sync::account(Accounts::get((int) $acc['id']), 60.0);
            printf("%s  %d messages, %d to go\n", $acc['email'], $r['total'], $r['pending']);
        } while (!$r['done']);
    } catch (AppError $e) {
        $failed++;
        fprintf(STDERR, "%s  %s\n", $acc['email'], $e->getMessage());
    }
}
Mailer::cleanUploads();
exit($failed ? 1 : 0);
