<?php
// Sets the cithiBox password. It can only be done here, on the server:
//   php bin/password.php
// Run it again whenever you need a new one. That signs out every browser, removes every passkey and lifts any lock-out.
// Run it as the user the website runs as, never as root.
declare(strict_types=1);

namespace CithiBox;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Do not run this as root: files it creates could not be written by the website.\nRun it as the site's own user, for example: sudo -u www-data php bin/password.php\n");
    exit(1);
}
/** Reads one line without showing it, where the terminal allows that. */
function ask(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    if (!stream_isatty(STDIN)) {
        $line = (string) fgets(STDIN); // piped in
    } elseif (PHP_OS_FAMILY === 'Windows' && function_exists('shell_exec')) {
        $line = (string) shell_exec('powershell -NoProfile -Command "$s = Read-Host -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"');
    } elseif (function_exists('system')) {
        system('stty -echo 2>/dev/null');
        $line = (string) fgets(STDIN);
        system('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    } else {
        $line = (string) fgets(STDIN); // this host allows no way to hide it
    }
    return rtrim($line, "\r\n");
}

try {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    $first = !Auth::isSetUp();
    $a = ask($first ? 'Choose a cithiBox password (at least 8 characters, 12 or more is better): ' : 'New cithiBox password: ');
    $b = ask('Type it again: ');
    if ($a !== $b) {
        fwrite(STDERR, "The two passwords do not match. Nothing was changed.\n");
        exit(1);
    }
    Auth::setPassword($a);
    echo $first ? "Password set. Open cithiBox in the browser and sign in.\n" : "Password changed. Every browser has been signed out and every passkey removed.\n";
} catch (AppError $e) {
    fwrite(STDERR, match ($e->key) {
        'password_short' => 'Use at least 8 characters. Nothing was changed.',
        'db_unavailable' => 'cithiBox cannot use its storage folder. Check that this user may write to it, and that the PHP extension pdo_sqlite is on.',
        default => "That did not work: $e->key $e->detail",
    } . "\n");
    exit(1);
}
