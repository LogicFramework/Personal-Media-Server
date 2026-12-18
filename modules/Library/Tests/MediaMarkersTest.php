<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Config\Pms;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Library\Markers\MediaMarkers;
use Modules\Library\Markers\SegmentMatcher;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Tests\Support\FakeProcessRunner;

/**
 * Intros and credits are found by comparing the sound of the episodes of a season, and the player
 * is told where they are.
 *
 * @internal
 */
final class MediaMarkersTest extends ActivityTestCase
{
    /** @var list<list<string>> */
    private array $commands = [];

    /** @return list<int> */
    private static function noise(int $count, int $seed): array
    {
        mt_srand($seed);

        return array_map(static fn (): int => mt_rand(0, 0xFFFFFFFF), range(1, $count));
    }

    /**
     * Episode n of the fake season: a recap of n × 50 values, the song (300 values), then its own
     * scenes; at the end the credits song (200 values) after n × 30 values of its own.
     */
    private function markers(): MediaMarkers
    {
        $song    = self::noise(300, 100);
        $credits = self::noise(200, 200);

        $runner = new FakeProcessRunner(function (array $command) use ($song, $credits): ProcessResult {
            $this->commands[] = $command;
            $path = $command[array_search('-i', $command, true) + 1];
            $n    = (int) preg_replace('/\D/', '', basename($path));
            $tail = $command[array_search('-ss', $command, true) + 1] !== '0';
            $values = $tail
                ? [...self::noise($n * 30, $n * 1000 + 1), ...$credits, ...self::noise(100, $n * 1000 + 2)]
                : [...self::noise($n * 50, $n * 1000 + 3), ...$song, ...self::noise(1000, $n * 1000 + 4)];

            return new ProcessResult(0, pack('V*', ...$values));
        });

        return new MediaMarkers($this->db, $runner, new MediaRoots(config(Pms::class)->mediaRoots), 'ffmpeg');
    }

    public function testTheIntroAndCreditsOfASeasonAreFoundAndGivenToThePlayer(): void
    {
        $show  = $this->show('Harbor Lights', ['1x1', '1x2', '1x3']);
        $alone = $this->show('Night Train', ['1x1']);
        $this->movie('Small Film');
        $markers = $this->markers();

        // Only the episodes that have another one in their season.
        $this->assertSame(3, $markers->runBatch());
        $this->assertNotContains($alone['files']['1x1'], array_map(static fn (array $c): string => $c[array_search('-i', $c, true) + 1], $this->commands));
        $this->assertSame(0, $markers->runBatch());

        $ms = static fn (int $items): int => (int) round($items * SegmentMatcher::ITEM_SECONDS * 1000);
        // The test files are named "Harbor Lights 1.mp4" and so on; 600 s long, the end read from 300 s.

        foreach (['1x1', '1x2', '1x3'] as $code) {
            $file  = $show['files'][$code];
            $n     = (int) preg_replace('/\D/', '', (string) $this->db->table('media_files')->select('relative_path')->where('id', $file)->get()->getRow('relative_path'));
            $found = $markers->of($file);

            $this->assertSame(['start_ms' => $ms($n * 50), 'end_ms' => $ms($n * 50 + 300)], $found['intro'], $code);
            $this->assertSame(['start_ms' => 300_000 + $ms($n * 30), 'end_ms' => 300_000 + $ms($n * 30 + 200)], $found['credits'], $code);
        }

        // FFmpeg only reads the first sound track; its output goes to the job, not to a file.
        $this->assertSame(['-map', '0:a:0', '-ac', '1', '-f', 'chromaprint', '-fp_format', 'raw', '-'], array_slice($this->commands[0], -9));

        // The player is told.
        $this->watchAs($this->ana);
        $session = json_decode((string) $this->play($show['files']['1x2'])->response()->getBody(), true);
        $this->assertSame($markers->of($show['files']['1x2']), $session['markers'] ?? null);
    }

    public function testAChangedFileIsListenedToAgainAndAFileWithoutMarkersReportsNone(): void
    {
        $show    = $this->show('Harbor Lights', ['1x1', '1x2']);
        $markers = $this->markers();
        $markers->runBatch();

        $this->db->table('media_files')->where('id', $show['files']['1x1'])->update(['size_bytes' => 999]);
        $this->assertSame([$show['files']['1x1']], array_column($markers->due(10), 'id'));
        $this->assertSame(['intro' => null, 'credits' => null], $markers->of(999_999));
    }
}
