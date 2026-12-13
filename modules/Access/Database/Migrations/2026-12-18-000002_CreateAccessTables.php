<?php

declare(strict_types=1);

namespace Modules\Access\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Invitation-only admission, email codes, grants, member limits, browser sessions,
 * renewable app credentials and browser-assisted sign-in (contract revision 2).
 * Times are Unix seconds. Secrets are stored only as hashes.
 */
final class CreateAccessTables extends Migration
{
    public function up(): void
    {
        $statements = [
            // One row per account: the verified email and what the account may do.
            <<<'SQL'
            CREATE TABLE account_access (
                user_id INTEGER PRIMARY KEY,
                email TEXT NOT NULL,
                email_verified_at INTEGER,
                status TEXT NOT NULL DEFAULT 'active',
                suspended_at INTEGER,
                access_expires_at INTEGER,
                max_streams INTEGER,
                max_devices INTEGER,
                max_height INTEGER,
                allow_transcoding INTEGER NOT NULL DEFAULT 0,
                allow_download INTEGER NOT NULL DEFAULT 0,
                invited_by INTEGER,
                created_at INTEGER NOT NULL,
                CONSTRAINT account_access_status_check CHECK (status IN ('active', 'suspended')),
                CONSTRAINT account_access_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL,
            'CREATE UNIQUE INDEX account_access_email ON account_access (email)',
            <<<'SQL'
            CREATE TABLE invitations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL,
                token_hash TEXT NOT NULL,
                email TEXT,
                label TEXT NOT NULL DEFAULT '',
                created_by INTEGER,
                expires_at INTEGER,
                max_uses INTEGER,
                uses INTEGER NOT NULL DEFAULT 0,
                grant_expires_at INTEGER,
                scopes TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(scopes)),
                limits TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(limits)),
                status TEXT NOT NULL DEFAULT 'active',
                revoked_at INTEGER,
                last_sent_at INTEGER,
                created_at INTEGER NOT NULL,
                CONSTRAINT invitations_kind_check CHECK (kind IN ('email', 'link')),
                CONSTRAINT invitations_status_check CHECK (status IN ('active', 'revoked')),
                CONSTRAINT invitations_email_check CHECK ((kind = 'email') = (email IS NOT NULL)),
                CONSTRAINT invitations_uses_check CHECK (uses >= 0 AND (max_uses IS NULL OR (max_uses >= 1 AND uses <= max_uses)))
            )
            SQL,
            'CREATE UNIQUE INDEX invitations_token ON invitations (token_hash)',
            <<<'SQL'
            CREATE TABLE invitation_redemptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                invitation_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                redeemed_at INTEGER NOT NULL,
                CONSTRAINT invitation_redemptions_unique UNIQUE (invitation_id, user_id),
                CONSTRAINT invitation_redemptions_invitation_fkey FOREIGN KEY (invitation_id) REFERENCES invitations(id) ON DELETE CASCADE,
                CONSTRAINT invitation_redemptions_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL,
            // scope: all (every library, including future ones), library, movie, series, collection.
            <<<'SQL'
            CREATE TABLE access_grants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                invitation_id INTEGER,
                scope TEXT NOT NULL,
                scope_id INTEGER,
                label TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL,
                expires_at INTEGER,
                revoked_at INTEGER,
                CONSTRAINT access_grants_scope_check CHECK (scope IN ('all', 'library', 'movie', 'series', 'collection')),
                CONSTRAINT access_grants_scope_id_check CHECK ((scope = 'all') = (scope_id IS NULL)),
                CONSTRAINT access_grants_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT access_grants_invitation_fkey FOREIGN KEY (invitation_id) REFERENCES invitations(id) ON DELETE SET NULL
            )
            SQL,
            'CREATE INDEX access_grants_user ON access_grants (user_id, revoked_at)',
            'CREATE UNIQUE INDEX access_grants_unique ON access_grants (user_id, scope, COALESCE(scope_id, 0), COALESCE(invitation_id, 0))',
            // One email-code attempt: bound to purpose, email and invitation. The code is a keyed hash.
            <<<'SQL'
            CREATE TABLE login_challenges (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tx_hash TEXT NOT NULL,
                purpose TEXT NOT NULL,
                email TEXT NOT NULL,
                invitation_id INTEGER,
                eligible INTEGER NOT NULL DEFAULT 0,
                code_hash TEXT,
                attempts INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'open',
                client_kind TEXT NOT NULL DEFAULT 'browser',
                client_name TEXT,
                client_platform TEXT,
                ip TEXT,
                created_at INTEGER NOT NULL,
                code_issued_at INTEGER,
                expires_at INTEGER NOT NULL,
                last_sent_at INTEGER,
                CONSTRAINT login_challenges_purpose_check CHECK (purpose IN ('login', 'invitation')),
                CONSTRAINT login_challenges_status_check CHECK (status IN ('open', 'used', 'dead'))
            )
            SQL,
            'CREATE UNIQUE INDEX login_challenges_tx ON login_challenges (tx_hash)',
            'CREATE INDEX login_challenges_email ON login_challenges (email, created_at)',
            // Registry of browser sessions: server-side expiry, listing and revocation.
            <<<'SQL'
            CREATE TABLE web_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL,
                name TEXT NOT NULL DEFAULT 'Browser',
                ip TEXT,
                created_at INTEGER NOT NULL,
                last_used_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                revoked_at INTEGER,
                CONSTRAINT web_sessions_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL,
            'CREATE UNIQUE INDEX web_sessions_token ON web_sessions (token_hash)',
            // Rotating refresh credentials of an app device.
            <<<'SQL'
            CREATE TABLE refresh_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                created_at INTEGER NOT NULL,
                rotated_at INTEGER,
                CONSTRAINT refresh_tokens_status_check CHECK (status IN ('active', 'rotated')),
                CONSTRAINT refresh_tokens_device_fkey FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
            )
            SQL,
            'CREATE UNIQUE INDEX refresh_tokens_hash ON refresh_tokens (token_hash)',
            // Browser-assisted sign-in of an app, bound by state and PKCE.
            <<<'SQL'
            CREATE TABLE native_authorizations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_code_hash TEXT NOT NULL,
                user_code_hash TEXT NOT NULL,
                name TEXT NOT NULL,
                platform TEXT NOT NULL,
                state TEXT NOT NULL,
                code_challenge TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                user_id INTEGER,
                decided_at INTEGER,
                expires_at INTEGER NOT NULL,
                CONSTRAINT native_authorizations_status_check CHECK (status IN ('pending', 'approved', 'denied', 'used')),
                CONSTRAINT native_authorizations_user_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL,
            'CREATE UNIQUE INDEX native_authorizations_device ON native_authorizations (device_code_hash)',
            'CREATE UNIQUE INDEX native_authorizations_user ON native_authorizations (user_code_hash)',
        ];

        foreach ($statements as $statement) {
            $this->db->query($statement);
        }

        // Accounts that exist already keep working: administrators and members of an installation
        // that predates invitations get an access row without a verified email, and a grant that
        // keeps what they see today (see Access\Services\LegacyAccess).
        $now = time();
        $this->db->query(
            "INSERT INTO account_access (user_id, email, email_verified_at, created_at)
             SELECT u.id, COALESCE((SELECT secret FROM auth_identities i WHERE i.user_id = u.id AND i.type = 'email_password' LIMIT 1), u.username || '@pms.invalid'), NULL, ?
             FROM users u",
            [$now],
        );

        // Explicit library shares keep working as library grants. A share with "everyone" does not
        // exist any more (it would widen access silently): the administrator invites people instead.
        $this->db->query(
            "INSERT INTO access_grants (user_id, scope, scope_id, label, created_at)
             SELECT s.user_id, 'library', s.library_id, 'Earlier share', ? FROM library_shares s",
            [$now],
        );
    }

    public function down(): void
    {
        foreach (['native_authorizations', 'refresh_tokens', 'web_sessions', 'login_challenges', 'access_grants', 'invitation_redemptions', 'invitations', 'account_access'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
