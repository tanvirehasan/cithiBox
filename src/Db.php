<?php
declare(strict_types=1);

namespace CithiBox;

use PDO;

/** One SQLite file in storage/. Nothing to install, create or sign in to. */
final class Db
{
    private static ?PDO $pdo = null;
    private static bool $inTx = false;
    /** Locks this request holds: name => [file handle, how often taken]. */
    private static array $held = [];

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        try {
            $file = self::file();
            $pdo = new PDO("sqlite:$file", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 30, // seconds to wait while another request is writing
            ]);
            // WAL lets the browser read while a sync writes.
            $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA foreign_keys=ON; PRAGMA temp_store=MEMORY; PRAGMA cache_size=-32000');
        } catch (\PDOException $e) {
            error_log('DB: ' . $e->getMessage());
            throw new AppError('db_unavailable', '', 503);
        }
        return self::$pdo = $pdo;
    }

    /**
     * storage/ must never be reachable from the web. In case it is, the file at
     * least has a name nobody can guess.
     */
    private static function file(): string
    {
        $find = fn() => glob(self::globSafe(CB_STORAGE) . '/mail-*.sqlite')[0] ?? null;
        if ($f = $find()) {
            return $f;
        }
        if (!self::lock('create', 10)) {
            throw new AppError('db_unavailable', '', 503);
        }
        try {
            if ($f = $find()) {
                return $f;
            }
            $f = CB_STORAGE . '/mail-' . bin2hex(random_bytes(12)) . '.sqlite';
            if (!@touch($f)) {
                error_log("DB: cannot write to " . CB_STORAGE);
                throw new AppError('db_unavailable', '', 503);
            }
            @chmod($f, 0600);
            return $f;
        } finally {
            self::unlock('create');
        }
    }

    private static function globSafe(string $dir): string
    {
        return preg_replace('/[\[\]*?{}]/', '[$0]', $dir);
    }

    /** Lets go of the file, so tests can delete it. */
    public static function close(): void
    {
        self::$pdo = null;
    }

    private static function run(string $sql, array $params): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        foreach (array_values($params) as $i => $v) {
            $st->bindValue($i + 1, is_bool($v) ? (int) $v : $v, match (true) {
                is_int($v), is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $st->execute();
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

    /** Returns how many rows it touched. */
    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    public static function insert(string $table, array $row): int
    {
        $cols = implode(',', array_map(fn($c) => "\"$c\"", array_keys($row)));
        self::run("INSERT INTO \"$table\" ($cols) VALUES (" . self::marks($row) . ')', $row);
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, int $id, array $row): void
    {
        $set = implode(',', array_map(fn($c) => "\"$c\"=?", array_keys($row)));
        self::run("UPDATE \"$table\" SET $set WHERE id=?", [...array_values($row), $id]);
    }

    /** "?,?,?" for an IN () list. Never call with an empty array. */
    public static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * "One of these columns contains this text", as a condition and its values.
     * SQLite only knows that A is a for the English alphabet, so for others the
     * usual spellings are listed. Bangla has no capitals and needs just one.
     */
    public static function contains(string $text, string ...$cols): array
    {
        $forms = preg_match('/[^\x00-\x7F]/', $text)
            ? array_values(array_unique([$text, mb_strtolower($text), mb_strtoupper($text), mb_convert_case($text, MB_CASE_TITLE)]))
            : [$text];
        $any = $args = [];
        foreach ($cols as $c) {
            foreach ($forms as $f) {
                $any[] = "$c LIKE ? ESCAPE '\\'";
                $args[] = '%' . addcslashes($f, '%_\\') . '%';
            }
        }
        return ['(' . implode(' OR ', $any) . ')', $args];
    }

    public static function isDuplicate(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? 0) === 19 && str_contains($e->getMessage(), 'UNIQUE');
    }

    /**
     * A named lock between requests; false if somebody else keeps it for longer
     * than $wait seconds. Taking it twice in one request is fine. The system
     * frees it when the request ends, however it ends.
     */
    public static function lock(string $name, int $wait): bool
    {
        if (isset(self::$held[$name])) {
            self::$held[$name][1]++;
            return true;
        }
        $fh = @fopen(CB_STORAGE . "/locks/$name.lock", 'c');
        if (!$fh) {
            error_log('Cannot write to ' . CB_STORAGE . '/locks');
            throw new AppError('db_unavailable', '', 503);
        }
        $until = microtime(true) + $wait;
        while (!flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($fh);
                return false;
            }
            usleep(20_000);
        }
        self::$held[$name] = [$fh, 1];
        return true;
    }

    public static function unlock(string $name): void
    {
        if (isset(self::$held[$name]) && --self::$held[$name][1] === 0) {
            flock(self::$held[$name][0], LOCK_UN);
            fclose(self::$held[$name][0]);
            unset(self::$held[$name]);
        }
    }

    /**
     * Serialises work on one mailbox between requests, so a background sync
     * never reads a folder halfway through a move. Re-entrant per request.
     */
    public static function locked(int $accountId, callable $fn): mixed
    {
        if (!self::lock("mbox_$accountId", 30)) {
            throw new AppError('busy', '', 503);
        }
        try {
            return $fn();
        } finally {
            self::unlock("mbox_$accountId");
        }
    }

    public static function tx(callable $fn): mixed
    {
        if (self::$inTx) {
            return $fn();
        }
        // IMMEDIATE: a transaction that reads first and writes later could otherwise fail halfway when another one writes.
        self::pdo()->exec('BEGIN IMMEDIATE');
        self::$inTx = true;
        try {
            $r = $fn();
            self::pdo()->exec('COMMIT');
            return $r;
        } catch (\Throwable $e) {
            try {
                self::pdo()->exec('ROLLBACK');
            } catch (\PDOException) { // SQLite already did, for example on a full disk
            }
            throw $e;
        } finally {
            self::$inTx = false;
        }
    }
}
