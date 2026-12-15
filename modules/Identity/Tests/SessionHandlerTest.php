<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use App\Session\SqliteHandler;
use Config\Session;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * The real session store on the SQLite file: the tests elsewhere use an array handler, so nothing
 * else would notice that sessions cannot be saved.
 *
 * @internal
 */
final class SessionHandlerTest extends IdentityTestCase
{
    private const ID = 'abcdef0123456789abcdef0123456789';

    public function testTheConfiguredDriverIsTheSqliteHandler(): void
    {
        $this->assertSame(SqliteHandler::class, (new Session())->driver);
    }

    public function testASessionIsWrittenReadBackAndDestroyed(): void
    {
        $handler = $this->handler();
        $data    = "user|a:1:{s:2:\"id\";i:7;}\0binary\xff";

        $handler->open('', 'ci_session');
        $this->assertSame('', $handler->read(self::ID));
        $this->assertTrue($handler->write(self::ID, $data));
        $this->assertTrue($handler->close());
        $this->seeInDatabase('ci_sessions', ['ip_address' => '10.0.0.1']);

        $other = $this->handler();
        $other->open('', 'ci_session');
        $this->assertSame($data, $other->read(self::ID));
        $this->assertTrue($other->write(self::ID, $data . 'more'));
        $other->close();

        $third = $this->handler();
        $third->open('', 'ci_session');
        $this->assertSame($data . 'more', $third->read(self::ID));
        $this->assertSame(1, $this->db->table('ci_sessions')->countAllResults());
        $this->assertTrue($third->destroy(self::ID));
        $this->assertSame(0, $this->db->table('ci_sessions')->countAllResults());
    }

    public function testOldSessionsAreRemovedAndNewOnesKept(): void
    {
        $handler = $this->handler();
        $handler->open('', 'ci_session');
        $handler->read(self::ID);
        // A signed-in session: an anonymous one is kept for a day only (SecurityFindingsTest).
        $handler->write(self::ID, 'user|a:1:{s:2:"id";i:7;}');
        $handler->close();
        $this->db->table('ci_sessions')->insert(['id' => 'ci_session:old', 'ip_address' => '10.0.0.1', 'timestamp' => '2020-01-01 00:00:00', 'data' => '']);

        $this->assertNotFalse($handler->gc(7200));

        $this->assertSame(1, $this->db->table('ci_sessions')->countAllResults());
        $this->dontSeeInDatabase('ci_sessions', ['id' => 'ci_session:old']);
    }

    private function handler(): SqliteHandler
    {
        return new SqliteHandler(config(Session::class), '10.0.0.1');
    }
}
