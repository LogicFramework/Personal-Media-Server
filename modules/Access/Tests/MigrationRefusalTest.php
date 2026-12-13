<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Modules\Access\Database\Migrations\OneIdentityPerAccount;
use ReflectionProperty;
use RuntimeException;

/**
 * The one-identity migration must stop before it writes anything when an account still has several
 * profiles, and say how to back up and proceed. It runs here on a throwaway in-memory database.
 *
 * @internal
 */
final class MigrationRefusalTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Database/Migrations/2026-12-18-000001_OneIdentityPerAccount.php';
    }

    private function memory(): BaseConnection
    {
        $db = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'foreignKeys' => false], false);
        $db->query('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT, pin_hash TEXT, pin_failed_attempts INTEGER DEFAULT 0, pin_lockouts INTEGER DEFAULT 0, pin_locked_until INTEGER)');
        $db->query('CREATE UNIQUE INDEX profiles_user_name ON profiles (user_id, name)');

        return $db;
    }

    private function migration(BaseConnection $db): OneIdentityPerAccount
    {
        $migration = new OneIdentityPerAccount(Database::forge($db));
        (new ReflectionProperty($migration, 'db'))->setValue($migration, $db);

        return $migration;
    }

    public function testAnAccountWithTwoProfilesStopsTheMigrationAndChangesNothing(): void
    {
        $db = $this->memory();
        $db->query("INSERT INTO profiles (user_id, name, pin_hash) VALUES (1, 'A', 'x'), (1, 'B', NULL), (2, 'C', NULL)");

        try {
            $this->migration($db)->up();
            $this->fail('The migration ran over a database it cannot merge.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('account 1: 2', $e->getMessage());
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            $this->assertStringContainsString('Back up', $e->getMessage());
        }

        $this->assertSame(3, (int) $db->query('SELECT COUNT(*) AS n FROM profiles')->getRow()->n);
        $this->assertSame('x', $db->query("SELECT pin_hash FROM profiles WHERE name = 'A'")->getRow()->pin_hash, 'No PIN was touched.');
        $this->assertSame([], $db->query("SELECT name FROM sqlite_master WHERE name = 'profiles_one_per_account'")->getResultArray());
    }

    public function testADatabaseWithOneProfilePerAccountIsMigrated(): void
    {
        $db = $this->memory();
        $db->query("INSERT INTO profiles (user_id, name) VALUES (1, 'A'), (2, 'B')");

        $this->migration($db)->up();

        $this->assertNotSame([], $db->query("SELECT name FROM sqlite_master WHERE name = 'profiles_one_per_account'")->getResultArray());
        $this->assertNotContains('pin_hash', $db->getFieldNames('profiles'));
        $this->assertSame(2, (int) $db->query('SELECT COUNT(*) AS n FROM profiles')->getRow()->n);
    }
}
