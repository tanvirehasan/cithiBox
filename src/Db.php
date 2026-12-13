<?php
declare(strict_types=1);

namespace CithiBox;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $c = config('db');
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        $base = "mysql:host={$c['host']};port={$c['port']};charset=utf8mb4";
        try {
            try {
                self::$pdo = new PDO("$base;dbname={$c['name']}", $c['user'], $c['pass'], $opts);
            } catch (\PDOException $e) {
                if ((int) $e->getCode() !== 1049) {
                    throw $e;
                }
                $name = str_replace('`', '', $c['name']);
                (new PDO($base, $c['user'], $c['pass'], $opts))
                    ->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci");
                self::$pdo = new PDO("$base;dbname={$c['name']}", $c['user'], $c['pass'], $opts);
            }
        } catch (\PDOException $e) {
            error_log('DB: ' . $e->getMessage());
            throw new AppError('db_unavailable', '', 503);
        }
        self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci, SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        return self::$pdo;
    }

    private static function run(string $sql, array $params): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute(array_values($params));
        return $st;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        return self::run($sql, $params)->fetch() ?: null;
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function col(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    public static function insert(string $table, array $row): int
    {
        $cols = implode(',', array_map(fn($c) => "`$c`", array_keys($row)));
        self::run("INSERT INTO `$table` ($cols) VALUES (" . self::marks($row) . ')', $row);
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, int $id, array $row): void
    {
        $set = implode(',', array_map(fn($c) => "`$c`=?", array_keys($row)));
        self::run("UPDATE `$table` SET $set WHERE id=?", [...array_values($row), $id]);
    }

    /** "?,?,?" for an IN () list. Never call with an empty array. */
    public static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * Serialises work on one mailbox between requests, so a background sync
     * never reads a folder halfway through a move. Re-entrant per request.
     */
    public static function locked(int $accountId, callable $fn): mixed
    {
        $name = config('db')['name'] . "_mbox_$accountId";
        if (!self::val('SELECT GET_LOCK(?, 30)', [$name])) {
            throw new AppError('busy', '', 503);
        }
        try {
            return $fn();
        } finally {
            self::val('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
