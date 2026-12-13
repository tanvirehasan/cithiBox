<?php
declare(strict_types=1);

namespace CithiBox;

use Horde_Imap_Client as H;
use Horde_Imap_Client_Exception as HEx;
use Horde_Imap_Client_Ids as Ids;
use Horde_Imap_Client_Socket as Socket;

/** Opens IMAP connections and turns the library's failures into AppErrors. */
final class Imap
{
    /** Tests swap in an in-memory mailbox here: fn(string $username): Socket */
    public static ?\Closure $connector = null;

    public static function forAccount(array $acc): Socket
    {
        return self::open($acc['imap_host'], (int) $acc['imap_port'], $acc['imap_secure'], $acc['username'], Crypto::decrypt($acc['password_enc']), (bool) $acc['verify_cert']);
    }

    public static function open(string $host, int $port, string $secure, string $user, string $pass, bool $verify): Socket
    {
        if (self::$connector) {
            return (self::$connector)($user);
        }
        $params = [
            'hostspec' => $host,
            'port' => $port,
            'secure' => $secure === 'none' ? false : $secure,
            'username' => $user,
            'password' => $pass,
            'timeout' => 20,
            // The library defaults to not checking certificates, so say it explicitly.
            'context' => ['ssl' => self::tlsOptions($host, $verify)],
        ];
        if (config('imap_debug')) {
            $params['debug'] = CB_STORAGE . '/logs/imap.log';
        }
        $c = new Socket($params);
        self::guard(fn() => $c->login());
        return $c;
    }

    public static function tlsOptions(string $host, bool $verify): array
    {
        return [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ];
    }

    /** Runs IMAP work, translating library exceptions. */
    public static function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (HEx $e) {
            $detail = trim($e->getMessage() . ' ' . ($e->details ?? ''));
            error_log('IMAP: ' . $detail);
            throw new AppError(match (true) {
                (bool) preg_match('/certificate|peer_name|CN=/i', $detail) => 'imap_cert',
                in_array($e->getCode(), [HEx::LOGIN_AUTHENTICATIONFAILED, HEx::LOGIN_AUTHORIZATIONFAILED, HEx::LOGIN_EXPIRED, HEx::LOGIN_NOAUTHMETHOD], true) => 'imap_auth',
                $e->getCode() === HEx::LOGIN_TLSFAILURE => 'imap_cert',
                in_array($e->getCode(), [HEx::SERVER_CONNECT, HEx::SERVER_READERROR, HEx::SERVER_READTIMEOUT, HEx::SERVER_WRITEERROR, HEx::DISCONNECT, HEx::LOGIN_UNAVAILABLE], true) => 'imap_connect',
                $e->getCode() === HEx::OVERQUOTA => 'imap_quota',
                default => 'imap_error',
            }, mb_substr($detail, 0, 400), 502);
        }
    }

    public static function ids(array $uids): Ids
    {
        return new Ids(array_map('intval', $uids));
    }

    /** @return int[] UIDs matching a flag state, or all of them. */
    public static function search(Socket $c, string $path, ?string $flag = null, bool $set = true): array
    {
        $q = new \Horde_Imap_Client_Search_Query();
        if ($flag !== null) {
            $q->flag($flag, $set);
        }
        $r = $c->search($path, $q, ['results' => [H::SEARCH_RESULTS_MATCH]]);
        return $r['match']->ids;
    }
}
