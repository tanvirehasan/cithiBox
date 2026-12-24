<?php
declare(strict_types=1);

namespace CithiBox;

/**
 * Signing in with a fingerprint, a face or a device PIN (WebAuthn).
 *
 * The device keeps a private key and signs a fresh challenge; only the public
 * key is stored here. No attestation is asked for, so no CBOR has to be read:
 * the browser hands over the public key in a form OpenSSL takes.
 */
final class Passkeys
{
    private const TTL = 300;
    private const MAX = 20;
    /** COSE numbers: ES256 (nearly everything) and RS256 (older Windows Hello). */
    private const ALGS = [-7, -257];
    private const PRESENT = 0x01;
    private const VERIFIED = 0x04;
    private const HAS_KEY = 0x40;

    /** For the settings window. */
    public static function all(): array
    {
        return array_map(
            fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'host' => (string) parse_url($r['origin'], PHP_URL_HOST), 'created' => (int) $r['created_at'], 'used' => (int) $r['used_at']],
            Db::all('SELECT id, name, origin, created_at, used_at FROM passkeys ORDER BY id'),
        );
    }

    public static function any(): bool
    {
        return (bool) Db::val('SELECT 1 FROM passkeys LIMIT 1');
    }

    /** What the browser needs to make a new passkey. The caller has checked the password. */
    public static function startAdd(): array
    {
        if ((int) Db::val('SELECT COUNT(*) FROM passkeys') >= self::MAX) {
            throw new AppError('passkey_many', (string) self::MAX);
        }
        $user = Settings::get('passkey_user');
        if (!$user) {
            Settings::set('passkey_user', $user = self::b64(random_bytes(32)));
        }
        return ['challenge' => self::challenge('add'), 'user' => $user, 'algs' => self::ALGS, 'known' => array_column(Db::all('SELECT cred FROM passkeys'), 'cred')];
    }

    public static function add(array $in): void
    {
        $challenge = self::take('add');
        $origin = self::client($in, 'webauthn.create', $challenge)['origin'];
        // Browsers already insist on this; it keeps a key made for an unsafe address out.
        $host = (string) parse_url($origin, PHP_URL_HOST);
        if ($host === '' || (parse_url($origin, PHP_URL_SCHEME) !== 'https' && $host !== 'localhost')) {
            throw self::bad();
        }
        $data = self::raw($in, 'data');
        $flags = self::flags($data, $host);
        $len = strlen($data) >= 55 ? unpack('n', $data, 53)[1] : 0;
        $id = substr($data, 55, $len);
        if (!($flags & self::HAS_KEY) || $len < 1 || strlen($id) !== $len || !hash_equals($id, self::raw($in, 'id'))) {
            throw self::bad();
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(self::raw($in, 'key')), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $d = $key ? openssl_pkey_get_details($key) : [];
        $fits = match ((int) ($in['alg'] ?? 0)) {
            -7 => ($d['ec']['curve_name'] ?? '') === 'prime256v1',
            -257 => isset($d['rsa']) && $d['bits'] >= 2048,
            default => false,
        };
        if (!$fits) {
            throw self::bad();
        }
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 60);
        try {
            Db::insert('passkeys', [
                'cred_hash' => hash('sha256', $id), 'cred' => self::b64($id), 'pubkey' => $pem, 'origin' => $origin,
                'sign_count' => self::count($data), 'name' => $name !== '' ? $name : 'Passkey', 'created_at' => time(), 'used_at' => 0,
            ]);
        } catch (\PDOException $e) {
            throw ($e->errorInfo[1] ?? 0) === 1062 ? new AppError('passkey_exists') : $e;
        }
    }

    public static function startLogin(): array
    {
        return ['challenge' => self::challenge('login')];
    }

    /** Returns only if the passkey is one of ours and signed the challenge just given to this browser. */
    public static function verify(array $in): void
    {
        $challenge = self::take('login');
        $client = self::client($in, 'webauthn.get', $challenge);
        $row = Db::one('SELECT * FROM passkeys WHERE cred_hash=?', [hash('sha256', self::raw($in, 'id'))]);
        if (!$row) {
            throw new AppError('passkey_unknown', '', 401);
        }
        $data = self::raw($in, 'data');
        // Both ES256 and RS256 sign with SHA-256.
        if (openssl_verify($data . hash('sha256', self::raw($in, 'client'), true), self::raw($in, 'sig'), $row['pubkey'], OPENSSL_ALGO_SHA256) !== 1) {
            throw self::bad();
        }
        // The address the passkey was made at is remembered, so nothing here depends on the Host header.
        self::flags($data, (string) parse_url($row['origin'], PHP_URL_HOST));
        if (!hash_equals($row['origin'], $client['origin'])) {
            throw new AppError('passkey_origin', $row['origin'], 401);
        }
        // Devices that count their signatures must count up; a lower number means a copied key. Synced passkeys always say 0.
        $n = self::count($data);
        if (($n > 0 || $row['sign_count'] > 0) && Db::exec('UPDATE passkeys SET sign_count=? WHERE id=? AND sign_count < ?', [$n, $row['id'], $n]) !== 1) {
            throw self::bad();
        }
        Db::exec('UPDATE passkeys SET used_at=? WHERE id=?', [time(), $row['id']]);
    }

    public static function delete(int $id): void
    {
        Db::exec('DELETE FROM passkeys WHERE id=?', [$id]);
    }

    public static function clear(): void
    {
        Db::exec('DELETE FROM passkeys');
    }

    /* ---------- the parts of an answer ---------- */

    private static function challenge(string $for): string
    {
        $c = self::b64(random_bytes(32));
        $_SESSION['passkey'] = ['for' => $for, 'c' => $c, 't' => time()];
        return $c;
    }

    /** Each challenge is good for one try. */
    private static function take(string $for): string
    {
        $p = $_SESSION['passkey'] ?? null;
        unset($_SESSION['passkey']);
        if (!$p || $p['for'] !== $for || $p['t'] < time() - self::TTL) {
            throw new AppError('passkey_late', '', 401);
        }
        return $p['c'];
    }

    private static function client(array $in, string $type, string $challenge): array
    {
        $c = json_decode(self::raw($in, 'client'), true);
        if (!is_array($c) || ($c['type'] ?? '') !== $type || !hash_equals($challenge, (string) ($c['challenge'] ?? '')) || !empty($c['crossOrigin']) || !is_string($c['origin'] ?? null)) {
            throw self::bad();
        }
        return $c;
    }

    /** Checks whom the answer is for, and that the device made sure of its owner. */
    private static function flags(string $data, string $host): int
    {
        if (strlen($data) < 37 || !hash_equals(hash('sha256', $host, true), substr($data, 0, 32))) {
            throw self::bad();
        }
        $flags = ord($data[32]);
        if (($flags & (self::PRESENT | self::VERIFIED)) !== (self::PRESENT | self::VERIFIED)) {
            throw self::bad();
        }
        return $flags;
    }

    private static function count(string $data): int
    {
        return unpack('N', $data, 33)[1];
    }

    private static function raw(array $in, string $k): string
    {
        $v = $in[$k] ?? null;
        $s = is_string($v) && $v !== '' ? base64_decode(strtr($v, '-_', '+/'), true) : false;
        if ($s === false || $s === '') {
            throw self::bad();
        }
        return $s;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function bad(): AppError
    {
        return new AppError('passkey_bad', '', 401);
    }
}
