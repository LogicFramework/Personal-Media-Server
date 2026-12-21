<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Two-factor sign-in with an authenticator app (ACC-03). The TOTP secret is sealed with the
 * installation key; recovery codes and challenge tokens are kept only as keyed hashes. A row of
 * two_factor_accounts without enabled_at is an enrolment that has not been confirmed with a code.
 */
final class CreateTwoFactor extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE two_factor_accounts (
                user_id INTEGER PRIMARY KEY,
                secret TEXT NOT NULL,
                enabled_at INTEGER,
                last_step INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                CONSTRAINT two_factor_accounts_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);

        $this->db->query(<<<'SQL'
            CREATE TABLE two_factor_recovery_codes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                code_hash TEXT NOT NULL,
                used_at INTEGER,
                CONSTRAINT two_factor_recovery_codes_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->db->query('CREATE UNIQUE INDEX two_factor_recovery_codes_hash ON two_factor_recovery_codes (user_id, code_hash)');

        $this->db->query(<<<'SQL'
            CREATE TABLE two_factor_challenges (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                token_hash TEXT NOT NULL,
                user_id INTEGER NOT NULL,
                client_kind TEXT NOT NULL,
                client_name TEXT,
                client_platform TEXT,
                ip TEXT,
                attempts INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'open',
                expires_at INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                CONSTRAINT two_factor_challenges_kind_check CHECK (client_kind IN ('browser', 'app', 'device')),
                CONSTRAINT two_factor_challenges_status_check CHECK (status IN ('open', 'used', 'locked')),
                CONSTRAINT two_factor_challenges_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->db->query('CREATE UNIQUE INDEX two_factor_challenges_token ON two_factor_challenges (token_hash)');
        $this->db->query('CREATE INDEX two_factor_challenges_expires ON two_factor_challenges (expires_at)');
    }

    public function down(): void
    {
        foreach (['two_factor_challenges', 'two_factor_recovery_codes', 'two_factor_accounts'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
