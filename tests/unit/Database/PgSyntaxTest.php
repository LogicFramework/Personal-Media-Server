<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\Sqlite\PgSyntax;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PgSyntaxTest extends TestCase
{
    public function testPlainSqlIsUntouched(): void
    {
        $sql = "SELECT a FROM t WHERE b = 'x::int' AND c = ?";

        $this->assertSame($sql, PgSyntax::translate($sql));
    }

    public function testCastsAndJsonbCasts(): void
    {
        $this->assertSame('SELECT CAST(a AS INTEGER) FROM t', PgSyntax::translate('SELECT a::int FROM t'));
        $this->assertSame('SELECT CAST(count(*) AS INTEGER)', PgSyntax::translate('SELECT count(*)::int'));
        $this->assertSame('SELECT ?', PgSyntax::translate('SELECT ?::jsonb'));
        $this->assertSame('SELECT CAST(? AS INTEGER)', PgSyntax::translate('SELECT ?::bigint'));
        $this->assertSame("SELECT '[]'", PgSyntax::translate("SELECT '[]'::jsonb"));
    }

    public function testIntervalExtractAndMakeDate(): void
    {
        $this->assertSame("WHERE x < datetime(now(), '-' || (3) || ' days')", PgSyntax::translate("WHERE x < now() - interval '3 days'"));
        $this->assertSame(
            "WHERE x < datetime(now(), '-' || (?) || ' days')",
            PgSyntax::translate('WHERE x < now() - make_interval(days => ?)'),
        );
        $this->assertSame(
            "(CAST(strftime('%s', now()) AS INTEGER) - CAST(strftime('%s', t.at) AS INTEGER))",
            PgSyntax::translate('extract(epoch FROM now() - t.at)'),
        );
        $this->assertSame("printf('%04d-%02d-%02d', t.year, 1, 1)", PgSyntax::translate('make_date(t.year, 1, 1)'));
    }

    public function testRowLocksAndSchemaPrefixAreRemoved(): void
    {
        $this->assertSame('SELECT * FROM t WHERE id = 1 ', PgSyntax::translate('SELECT * FROM t WHERE id = 1 FOR UPDATE'));
        $this->assertSame('SELECT pms_fold(a)', PgSyntax::translate('SELECT public.pms_fold(a)'));
    }
}
