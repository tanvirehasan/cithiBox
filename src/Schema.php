<?php
declare(strict_types=1);

namespace CithiBox;

final class Schema
{
    private const VERSION = 1;

    public static function ensure(): void
    {
        if (self::version() >= self::VERSION) {
            return;
        }
        Db::tx(function () {
            if (self::version() < self::VERSION) { // another request may have done it while this one waited
                foreach (self::tables() as $sql) {
                    Db::pdo()->exec($sql);
                }
                Db::pdo()->exec('PRAGMA user_version=' . self::VERSION);
            }
        });
    }

    private static function version(): int
    {
        return (int) Db::val('PRAGMA user_version');
    }

    private static function tables(): array
    {
        // AUTOINCREMENT where ids appear in addresses and undo lists: a number is never given out twice.
        return [
            'CREATE TABLE settings (
                k TEXT PRIMARY KEY,
                v TEXT NOT NULL
            ) WITHOUT ROWID',

            "CREATE TABLE accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                name TEXT NOT NULL DEFAULT '',
                color TEXT NOT NULL DEFAULT '#0b57d0',
                username TEXT NOT NULL,
                auth TEXT NOT NULL DEFAULT 'password',
                password_enc TEXT NOT NULL,
                imap_host TEXT NOT NULL,
                imap_port INTEGER NOT NULL DEFAULT 993,
                imap_secure TEXT NOT NULL DEFAULT 'ssl',
                smtp_host TEXT NOT NULL,
                smtp_port INTEGER NOT NULL DEFAULT 465,
                smtp_secure TEXT NOT NULL DEFAULT 'ssl',
                verify_cert INTEGER NOT NULL DEFAULT 1,
                signature TEXT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                folders_at INTEGER NOT NULL DEFAULT 0,
                synced_at INTEGER NOT NULL DEFAULT 0,
                sync_error TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL
            )",

            "CREATE TABLE folders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                path TEXT NOT NULL,
                path_hash TEXT NOT NULL,
                name TEXT NOT NULL COLLATE NOCASE,
                delimiter TEXT NOT NULL DEFAULT '.',
                role TEXT NULL,
                selectable INTEGER NOT NULL DEFAULT 1,
                uidvalidity INTEGER NOT NULL DEFAULT 0,
                total INTEGER NOT NULL DEFAULT 0,
                pending INTEGER NOT NULL DEFAULT 0,
                sig TEXT NOT NULL DEFAULT '',
                checked_at INTEGER NOT NULL DEFAULT 0,
                UNIQUE (account_id, path_hash)
            )",

            'CREATE TABLE threads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE
            )',
            'CREATE INDEX threads_account ON threads (account_id)',

            // Every Message-ID seen so far, whether we hold the message or only a reference to it.
            'CREATE TABLE thread_refs (
                account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                ref_hash TEXT NOT NULL,
                thread_id INTEGER NOT NULL,
                PRIMARY KEY (account_id, ref_hash)
            ) WITHOUT ROWID',
            'CREATE INDEX refs_thread ON thread_refs (thread_id)',

            "CREATE TABLE messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                folder_id INTEGER NOT NULL REFERENCES folders(id) ON DELETE CASCADE,
                uid INTEGER NOT NULL,
                thread_id INTEGER NOT NULL,
                mid_hash TEXT NOT NULL,
                date_ts INTEGER NOT NULL,
                size INTEGER NOT NULL DEFAULT 0,
                seen INTEGER NOT NULL DEFAULT 0,
                flagged INTEGER NOT NULL DEFAULT 0,
                answered INTEGER NOT NULL DEFAULT 0,
                draft INTEGER NOT NULL DEFAULT 0,
                has_attach INTEGER NOT NULL DEFAULT 0,
                subject TEXT NOT NULL,
                from_name TEXT NOT NULL DEFAULT '',
                from_email TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
                snippet TEXT NOT NULL DEFAULT '',
                addr_json TEXT NOT NULL,
                message_id TEXT NOT NULL,
                in_reply_to TEXT NOT NULL,
                refs TEXT NOT NULL,
                UNIQUE (folder_id, uid)
            )",
            'CREATE INDEX msg_list ON messages (folder_id, thread_id, date_ts)',
            'CREATE INDEX msg_unread ON messages (folder_id, thread_id) WHERE seen=0',
            'CREATE INDEX msg_flagged ON messages (folder_id) WHERE flagged=1',
            'CREATE INDEX msg_thread ON messages (thread_id)',
            'CREATE INDEX msg_mid ON messages (account_id, mid_hash)',

            // Kept apart from messages so list queries never drag body text along.
            'CREATE TABLE message_text (
                message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
                body TEXT NOT NULL
            )',

            'CREATE TABLE bodies (
                message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
                html TEXT NOT NULL,
                plain TEXT NOT NULL,
                parts TEXT NOT NULL
            )',

            "CREATE TABLE contacts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                name TEXT NOT NULL DEFAULT '',
                sent_count INTEGER NOT NULL DEFAULT 0,
                recv_count INTEGER NOT NULL DEFAULT 0,
                last_ts INTEGER NOT NULL DEFAULT 0,
                trust_images INTEGER NOT NULL DEFAULT 0
            )",

            'CREATE TABLE uploads (
                token TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                mime TEXT NOT NULL,
                size INTEGER NOT NULL,
                created_at INTEGER NOT NULL
            ) WITHOUT ROWID',

            // Recent tries at the cithiBox password, by address (hashed).
            'CREATE TABLE login_fails (
                client TEXT PRIMARY KEY,
                n INTEGER NOT NULL,
                t INTEGER NOT NULL
            ) WITHOUT ROWID',

            // Public keys only; the private halves never leave the owner's devices.
            'CREATE TABLE passkeys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cred_hash TEXT NOT NULL UNIQUE,
                cred TEXT NOT NULL,
                pubkey TEXT NOT NULL,
                origin TEXT NOT NULL,
                sign_count INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                used_at INTEGER NOT NULL DEFAULT 0
            )',
        ];
    }
}
