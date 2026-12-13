<?php

declare(strict_types=1);

namespace Modules\Access\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Contract revision 2: one personal identity per account. The profile row stays as that
 * identity (viewing data keeps pointing at it); a unique index makes a second one impossible
 * and the PIN columns, which only separated profiles of one account, go.
 *
 * An installation where some account has several profiles cannot be merged without choosing
 * which viewing history survives. This migration therefore stops before it writes anything
 * and says how to proceed, instead of deleting data.
 */
final class OneIdentityPerAccount extends Migration
{
    public function up(): void
    {
        $rows = $this->db->query(
            'SELECT user_id, COUNT(*) AS n FROM profiles GROUP BY user_id HAVING COUNT(*) > 1',
        )->getResultArray();

        if ($rows !== []) {
            throw new RuntimeException(
                'This database has accounts with more than one profile ('
                . implode(', ', array_map(static fn (array $r): string => 'account ' . $r['user_id'] . ': ' . $r['n'], $rows))
                . '). Contract revision 2 allows exactly one identity per account. Nothing was changed. '
                . 'Back up writable/pms.sqlite (docs/DEPLOYMENT.md#backups), then either delete the extra '
                . 'profiles in the old version (Admin > Accounts), or start a fresh database and sign in again. '
                . 'A development database may be reset; a production one never automatically.',
            );
        }

        $this->db->query('CREATE UNIQUE INDEX profiles_one_per_account ON profiles (user_id)');
        $this->db->query('DROP INDEX IF EXISTS profiles_user_name');

        foreach (['pin_hash', 'pin_failed_attempts', 'pin_lockouts', 'pin_locked_until'] as $column) {
            $this->db->query('ALTER TABLE profiles DROP COLUMN ' . $column);
        }
    }

    public function down(): void
    {
        // Not reversible: the PINs are gone.
    }
}
