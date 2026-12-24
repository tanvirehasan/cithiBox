<?php
declare(strict_types=1);

namespace CithiBox;

final class Settings
{
    /** What the owner can change from the settings screen, with defaults. */
    private const USER_DEFAULTS = [
        'lang' => 'en',
        'undo_seconds' => 5,
        'images' => 'ask',       // ask | always
        'notify' => false,
        'page_size' => 50,
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $v = Db::val('SELECT v FROM settings WHERE k=?', [$key]);
        return $v === null ? $default : json_decode($v, true);
    }

    public static function set(string $key, mixed $value): void
    {
        Db::exec('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT DO UPDATE SET v=excluded.v', [$key, json_encode($value, JSON_UNESCAPED_UNICODE)]);
    }

    public static function user(): array
    {
        return array_merge(self::USER_DEFAULTS, ['notify' => Auth::desktop()], self::get('user', []));
    }

    public static function saveUser(array $in): array
    {
        $cur = self::user();
        if (in_array($in['lang'] ?? null, ['en', 'bn'], true)) {
            $cur['lang'] = $in['lang'];
        }
        if (in_array($in['images'] ?? null, ['ask', 'always'], true)) {
            $cur['images'] = $in['images'];
        }
        if (isset($in['undo_seconds'])) {
            $cur['undo_seconds'] = max(0, min(30, (int) $in['undo_seconds']));
        }
        if (isset($in['page_size'])) {
            $cur['page_size'] = max(25, min(100, (int) $in['page_size']));
        }
        if (isset($in['notify'])) {
            $cur['notify'] = (bool) $in['notify'];
        }
        self::set('user', $cur);
        return $cur;
    }
}
