<?php

declare(strict_types=1);

namespace Modules\Sources\Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * The Sources tables on the PostgreSQL test database.
 */
abstract class SourcesDatabaseTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('Postgre', $this->db->DBDriver, 'Sources tests need the PostgreSQL test database.');
    }

    protected function sourceId(string $name = 'Example'): int
    {
        $this->db->table('external_sources')->insert(['name' => $name, 'base_url' => 'https://example.org/']);

        return (int) $this->db->insertID();
    }
}
