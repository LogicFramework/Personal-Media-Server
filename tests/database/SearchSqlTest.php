<?php

declare(strict_types=1);

namespace Tests\database;

use App\Database\Dialect;
use App\Database\Sqlite\WordSimilarity;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ADR-18: the name search gives the same answers on SQLite as on PostgreSQL (T10.4).
 *
 * @internal
 */
final class SearchSqlTest extends CIUnitTestCase
{
    private const NAMES = [
        'Amélie', 'The Matrix', 'Matrix Reloaded', 'Zażółć gęślą jaźń', 'Léon', 'Star Wars', '100% Wolf', '1000 Ways',
    ];

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-search-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testWordSimilarityFollowsPgTrgm(): void
    {
        // The example of the PostgreSQL manual.
        $this->assertEqualsWithDelta(0.8, WordSimilarity::of('word', 'two words'), 0.001);
        $this->assertSame(1.0, WordSimilarity::of('matrix', 'matrix'));
        $this->assertSame(0.0, WordSimilarity::of('abc', 'xyz'));
        $this->assertSame(0.0, WordSimilarity::of('', 'xyz'));
        $this->assertSame(0.0, WordSimilarity::of(null, 'xyz'));
        $this->assertGreaterThan(0.4, WordSimilarity::of('matrx', 'the matrix'));
        $this->assertLessThan(0.4, WordSimilarity::of('matrx', 'star wars'));
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function searches(): array
    {
        return [
            'part of a name'          => ['matrix', '%matrix%', ['Matrix Reloaded', 'The Matrix']],
            'accents are ignored'     => ['amelie', '%amelie%', ['Amélie']],
            'accents in the text'     => ['léon', '%léon%', ['Léon']],
            'polish letters'          => ['zazolc', '%zazolc%', ['Zażółć gęślą jaźń']],
            'typos'                   => ['matrx', '%matrx%', ['Matrix Reloaded', 'The Matrix']],
            'nothing close'           => ['qqqqqq', '%qqqqqq%', []],
            'a percent is not a wild' => ['0\\%', '%0\\%%', ['100% Wolf']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('searches')]
    public function testBothDatabasesFindTheSame(string $key, string $pattern, array $expected): void
    {
        foreach ($this->connections() as $driver => $db) {
            $this->assertSame($expected, $this->search($db, $key, $pattern), $driver);
        }
    }

    public function testClosestNameComesFirst(): void
    {
        foreach ($this->connections() as $driver => $db) {
            $sql  = Dialect::of($db);
            $name = $sql->fold('name');
            $rows = $db->query(
                "SELECT name FROM names ORDER BY ({$name} = {$sql->fold('?')}) DESC, COALESCE({$sql->closeness($sql->fold('?'), $name)}, 0) DESC, name",
                ['matrix', 'matrix'],
            )->getResultArray();

            $this->assertSame(['Matrix Reloaded', 'The Matrix'], array_slice(array_column($rows, 'name'), 0, 2), $driver);
        }
    }

    /**
     * @return list<string>
     */
    private function search(BaseConnection $db, string $key, string $pattern): array
    {
        $sql = Dialect::of($db);
        $sql->typoThreshold($db, '0.4');
        $name  = $sql->fold('name');
        $match = $sql->like($name, $sql->fold('?'));
        $binds = [$pattern];
        $plain = str_replace('\\', '', $key);

        // As in the repositories: typos from four characters on.
        if (mb_strlen($plain) >= 4) {
            $match .= ' OR ' . $sql->typo('?', $name, '0.4');
            $binds[] = $plain;
        }

        $rows = $db->query("SELECT name FROM names WHERE {$match} ORDER BY name", $binds)->getResultArray();

        return array_column($rows, 'name');
    }

    /**
     * @return array<string, BaseConnection>
     */
    private function connections(): array
    {
        $sqlite = Database::connect([...(new Database())->sqlite, 'database' => $this->file], false);
        $all    = ['sqlite' => $sqlite];
        $shared = Database::connect();

        if (! Dialect::of($shared)->isSqlite()) {
            $all['postgres'] = $shared;
        }

        foreach ($all as $db) {
            $db->query('DROP TABLE IF EXISTS names');
            $db->query('CREATE TEMPORARY TABLE names (name text NOT NULL)');

            foreach (self::NAMES as $name) {
                $db->query('INSERT INTO names (name) VALUES (?)', [$name]);
            }
        }

        return $all;
    }
}
