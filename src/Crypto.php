<?php
declare(strict_types=1);

namespace CithiBox;

/** Mailbox passwords are encrypted at rest; the key lives outside the database. */
final class Crypto
{
    private static function key(): string
    {
        $file = CB_STORAGE . '/key.php';
        if (!is_file($file)) {
            if (Db::val('SELECT COUNT(*) FROM accounts')) {
                // A fresh key would silently make every saved password unreadable.
                throw new AppError('key_missing', 'storage/key.php', 500);
            }
            $fh = @fopen($file, 'x');
            if ($fh) {
                fwrite($fh, "<?php\n// Encrypts the saved mailbox passwords. Back this file up and keep it private.\nreturn '" . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)) . "';\n");
                fclose($fh);
                @chmod($file, 0600);
            }
        }
        return base64_decode(require $file);
    }

    public static function encrypt(#[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $enc): string
    {
        $raw = base64_decode($enc);
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        if ($plain === false) {
            throw new AppError('key_mismatch', 'storage/key.php', 500);
        }
        return $plain;
    }
}
