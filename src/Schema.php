<?php
declare(strict_types=1);

namespace CithiBox;

final class Schema
{
    private const VERSION = 4;

    public static function ensure(): void
    {
        try {
            $v = (int) Db::val("SELECT v FROM settings WHERE k='schema_version'");
        } catch (\PDOException) {
            $v = 0;
        }
        if ($v >= self::VERSION) {
            return;
        }
        foreach (self::tables() as $sql) {
            Db::pdo()->exec($sql);
        }
        if ($v === 1) {
            self::addColumn("ALTER TABLE accounts ADD COLUMN auth VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'password' AFTER username");
        }
        if ($v > 0) {
            Db::exec("DELETE FROM settings WHERE k='login_fails'"); // the old count was shared by everybody
        }
        Settings::set('schema_version', self::VERSION);
    }

    private static function addColumn(string $sql): void
    {
        try {
            Db::pdo()->exec($sql);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1060) { // already there: another request upgraded at the same moment
                throw $e;
            }
        }
    }

    private static function tables(): array
    {
        $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci ROW_FORMAT=DYNAMIC';
        return [
            "CREATE TABLE IF NOT EXISTS settings (
                k VARCHAR(64) CHARACTER SET ascii PRIMARY KEY,
                v MEDIUMTEXT NOT NULL
            ) $o",

            "CREATE TABLE IF NOT EXISTS accounts (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                name VARCHAR(190) NOT NULL DEFAULT '',
                color CHAR(7) NOT NULL DEFAULT '#0b57d0',
                username VARCHAR(190) NOT NULL,
                auth VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'password',
                password_enc TEXT NOT NULL,
                imap_host VARCHAR(190) NOT NULL,
                imap_port SMALLINT UNSIGNED NOT NULL DEFAULT 993,
                imap_secure VARCHAR(8) NOT NULL DEFAULT 'ssl',
                smtp_host VARCHAR(190) NOT NULL,
                smtp_port SMALLINT UNSIGNED NOT NULL DEFAULT 465,
                smtp_secure VARCHAR(8) NOT NULL DEFAULT 'ssl',
                verify_cert TINYINT(1) NOT NULL DEFAULT 1,
                signature MEDIUMTEXT NULL,
                position INT NOT NULL DEFAULT 0,
                folders_at INT UNSIGNED NOT NULL DEFAULT 0,
                synced_at INT UNSIGNED NOT NULL DEFAULT 0,
                sync_error VARCHAR(500) NOT NULL DEFAULT '',
                created_at INT UNSIGNED NOT NULL
            ) $o",

            "CREATE TABLE IF NOT EXISTS folders (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                path VARCHAR(500) COLLATE utf8mb4_bin NOT NULL,
                path_hash CHAR(32) CHARACTER SET ascii NOT NULL,
                name VARCHAR(255) NOT NULL,
                delimiter VARCHAR(4) NOT NULL DEFAULT '.',
                role VARCHAR(16) CHARACTER SET ascii NULL,
                selectable TINYINT(1) NOT NULL DEFAULT 1,
                uidvalidity BIGINT UNSIGNED NOT NULL DEFAULT 0,
                total INT UNSIGNED NOT NULL DEFAULT 0,
                pending INT UNSIGNED NOT NULL DEFAULT 0,
                sig VARCHAR(190) CHARACTER SET ascii NOT NULL DEFAULT '',
                checked_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY u_path (account_id, path_hash),
                KEY k_role (role),
                CONSTRAINT fk_folder_acc FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
            ) $o",

            "CREATE TABLE IF NOT EXISTS threads (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                CONSTRAINT fk_thread_acc FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
            ) $o",

            // Every Message-ID seen so far, whether we hold the message or only a reference to it.
            "CREATE TABLE IF NOT EXISTS thread_refs (
                account_id INT UNSIGNED NOT NULL,
                ref_hash CHAR(32) CHARACTER SET ascii NOT NULL,
                thread_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (account_id, ref_hash),
                KEY k_thread (thread_id),
                CONSTRAINT fk_ref_acc FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
            ) $o",

            "CREATE TABLE IF NOT EXISTS messages (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                account_id INT UNSIGNED NOT NULL,
                folder_id INT UNSIGNED NOT NULL,
                uid BIGINT UNSIGNED NOT NULL,
                thread_id BIGINT UNSIGNED NOT NULL,
                mid_hash CHAR(32) CHARACTER SET ascii NOT NULL,
                message_id TEXT NOT NULL,
                in_reply_to TEXT NOT NULL,
                refs TEXT NOT NULL,
                subject TEXT NOT NULL,
                from_name VARCHAR(255) NOT NULL DEFAULT '',
                from_email VARCHAR(255) NOT NULL DEFAULT '',
                addr_json MEDIUMTEXT NOT NULL,
                date_ts INT UNSIGNED NOT NULL,
                size INT UNSIGNED NOT NULL DEFAULT 0,
                seen TINYINT(1) NOT NULL DEFAULT 0,
                flagged TINYINT(1) NOT NULL DEFAULT 0,
                answered TINYINT(1) NOT NULL DEFAULT 0,
                draft TINYINT(1) NOT NULL DEFAULT 0,
                has_attach TINYINT(1) NOT NULL DEFAULT 0,
                snippet VARCHAR(300) NOT NULL DEFAULT '',
                UNIQUE KEY u_uid (folder_id, uid),
                KEY k_list (folder_id, thread_id, date_ts),
                KEY k_unread (folder_id, seen, thread_id),
                KEY k_flag (flagged, folder_id),
                KEY k_thread (thread_id),
                KEY k_mid (account_id, mid_hash),
                CONSTRAINT fk_msg_folder FOREIGN KEY (folder_id) REFERENCES folders(id) ON DELETE CASCADE
            ) $o",

            // Kept apart from messages so list queries never drag body text along.
            "CREATE TABLE IF NOT EXISTS message_text (
                message_id BIGINT UNSIGNED PRIMARY KEY,
                body MEDIUMTEXT NOT NULL,
                CONSTRAINT fk_text_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
            ) $o",

            "CREATE TABLE IF NOT EXISTS bodies (
                message_id BIGINT UNSIGNED PRIMARY KEY,
                html LONGTEXT NOT NULL,
                plain LONGTEXT NOT NULL,
                parts MEDIUMTEXT NOT NULL,
                CONSTRAINT fk_body_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
            ) $o",

            "CREATE TABLE IF NOT EXISTS contacts (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL DEFAULT '',
                sent_count INT UNSIGNED NOT NULL DEFAULT 0,
                recv_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_ts INT UNSIGNED NOT NULL DEFAULT 0,
                trust_images TINYINT(1) NOT NULL DEFAULT 0
            ) $o",

            "CREATE TABLE IF NOT EXISTS uploads (
                token CHAR(32) CHARACTER SET ascii PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                mime VARCHAR(190) NOT NULL,
                size INT UNSIGNED NOT NULL,
                created_at INT UNSIGNED NOT NULL
            ) $o",

            // Recent tries at the cithiBox password, by address (hashed).
            "CREATE TABLE IF NOT EXISTS login_fails (
                client CHAR(16) CHARACTER SET ascii PRIMARY KEY,
                n INT UNSIGNED NOT NULL,
                t INT UNSIGNED NOT NULL,
                KEY k_t (t)
            ) $o",

            // Public keys only; the private halves never leave the owner's devices.
            "CREATE TABLE IF NOT EXISTS passkeys (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                cred_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
                cred TEXT CHARACTER SET ascii NOT NULL,
                pubkey TEXT CHARACTER SET ascii NOT NULL,
                origin VARCHAR(300) NOT NULL,
                sign_count INT UNSIGNED NOT NULL DEFAULT 0,
                name VARCHAR(190) NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                used_at INT UNSIGNED NOT NULL DEFAULT 0
            ) $o",
        ];
    }
}
