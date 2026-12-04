<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseRequest;

/**
 * Invented file names through the real GuessIt, as one batch (T3.6).
 *
 * @internal
 */
final class FilenameCorpusTest extends CIUnitTestCase
{
    /** @var array<string, ParsedName>|null */
    private static ?array $results = null;

    public function testCorpusIsLargeEnough(): void
    {
        $this->assertGreaterThanOrEqual(100, count(self::corpus()));
        $this->assertCount(count(self::corpus()), self::results());
    }

    /**
     * @dataProvider provideName
     *
     * @param array<string, mixed> $expected
     */
    public function testName(string $path, array $expected): void
    {
        $parsed = self::results()[$path];

        if ($expected['type'] === 'unrecognized') {
            $this->assertSame(ParsedKind::Unrecognized, $parsed->kind);
            $this->assertNotSame([], $parsed->issues);

            return;
        }

        $this->assertSame(
            [
                'type'     => $expected['type'],
                'title'    => $expected['title'],
                'year'     => $expected['year'] ?? null,
                'season'   => $expected['season'] ?? null,
                'episodes' => $expected['episodes'] ?? [],
                'part'     => $expected['part'] ?? null,
            ],
            [
                'type'     => $parsed->kind->value,
                'title'    => $parsed->title,
                'year'     => $parsed->year,
                'season'   => $parsed->season,
                'episodes' => $parsed->episodes,
                'part'     => $parsed->part,
            ],
        );
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideName(): iterable
    {
        foreach (self::corpus() as $case) {
            yield $case['path'] => [$case['path'], $case['expect']];
        }
    }

    /**
     * @return list<array{path: string, library: string, expect: array<string, mixed>}>
     */
    private static function corpus(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/Fixtures/filenames.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, ParsedName>
     */
    private static function results(): array
    {
        if (self::$results === null) {
            $requests = [];

            foreach (self::corpus() as $case) {
                $requests[$case['path']] = new ParseRequest($case['path'], LibraryKind::from($case['library']));
            }

            self::$results = service('filenameParser', false)->parseBatch($requests);
        }

        return self::$results;
    }
}
