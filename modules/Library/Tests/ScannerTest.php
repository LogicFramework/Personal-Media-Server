<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use App\Database\Flag;
use Modules\Library\Process\ProcessException;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Scan\ScanStatus;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * Recursive and incremental scanning, probing and subtitle rows (T3.2, T3.5, T3.7).
 *
 * @internal
 */
final class ScannerTest extends LibraryTestCase
{
    public function testFindsVideosRecursivelyAndIgnoresTheRest(): void
    {
        $this->file('movies/Film (2001)/Film (2001).mkv');
        $this->file('movies/a/b/c/Deep.MP4');
        $this->file('movies/The Sample (2019).mkv');
        $this->file('movies/Big-sample.mkv', str_repeat('x', 2000));

        foreach ([
            'notes.txt', '.hidden.mkv', '.trash/old.mkv', 'Film (2001)/._Film (2001).mkv', 'sample.mkv',
            'Film (2001)/film-sample.mkv', 'Film (2001)/Sample/clip.mkv', 'half.partial.mkv', 'extras/making of.mkv',
            '@eaDir/thumb.mkv',
        ] as $ignored) {
            $this->file('movies/' . $ignored);
        }

        $summary = $this->scan($this->library());

        $this->assertSame(ScanStatus::Completed, $summary->status);
        $this->assertSame(
            ['Big-sample.mkv', 'Film (2001)/Film (2001).mkv', 'The Sample (2019).mkv', 'a/b/c/Deep.MP4'],
            $this->sortedPaths(),
        );
        $this->assertSame([4, 4, 0], [$summary->seen, $summary->added, $summary->errors]);
    }

    public function testANameThatReadsDifferentlyIsMatchedAgain(): void
    {
        $this->file('movies/One (2001).mkv');
        $this->file('movies/Two (2002).mkv');
        $this->scan($this->library());
        $ids        = array_map(intval(...), array_column($this->db->table('media_files')->orderBy('id')->get()->getResultArray(), 'id'));
        $repository = new MediaFileRepository($this->db);
        $read       = static fn (string $title): ParsedName => new ParsedName(ParsedKind::Movie, title: $title, raw: ['title' => $title]);

        foreach ($ids as $id) {
            $repository->storeParsed($id, $read('Same'));
        }

        $this->db->table('media_files')->where('id', $ids[0])->update(['match_status' => 'matched']);
        $this->db->table('media_files')->where('id', $ids[1])->update(['match_status' => 'manual']);
        $status = fn (int $id): string => $this->db->table('media_files')->where('id', $id)->get()->getRowArray()['match_status'];

        // The same reading changes nothing.
        $repository->storeParsed($ids[0], $read('Same'));
        $this->assertSame('matched', $status($ids[0]));

        // Another reading sends the file to the matcher, but never overrides a person.
        $repository->storeParsed($ids[0], $read('Other'));
        $repository->storeParsed($ids[1], $read('Other'));
        $this->assertSame(['pending', 'manual'], [$status($ids[0]), $status($ids[1])]);
    }

    public function testTellsWhichPartOfTheScanIsGoingOn(): void
    {
        $this->file('movies/One (2001).mkv');
        $this->file('movies/Two (2002).mkv');
        $notes = [];

        $this->scanner(2)->scan($this->library()->id, ScanKind::Incremental, false, static function (int $percent, string $note = '') use (&$notes): void {
            $notes[$note] = true;
        });

        $this->assertArrayHasKey('walking', $notes);
        $this->assertArrayHasKey('registering', $notes);
        $this->assertArrayHasKey('subtitles', $notes);
        $this->assertArrayHasKey('reading|0|2', $notes);
        $this->assertArrayHasKey('reading|1|2', $notes);
    }

    public function testStoresWhatWasReadAboutAFile(): void
    {
        $path    = $this->file('movies/Film.mkv', 'some content');
        $library = $this->library();
        $this->scan($library);

        $row = $this->rows()['Film.mkv'];
        $this->assertSame(['present', 'pending', 'matroska,webm', '12', '60000'], [
            $row['status'], $row['match_status'], $row['container'], (string) $row['size_bytes'], (string) $row['duration_ms'],
        ]);
        $this->assertNull($row['last_error']);
        $this->assertNotNull($row['probed_at']);
        $this->assertStringStartsWith('12:', $row['fingerprint']);
        $this->assertSame(['title' => 'Film.mkv'], json_decode($row['parsed'], true));
        $this->assertSame(filemtime($path), strtotime($row['modified_at']));

        $streams = $this->db->table('media_streams')->orderBy('stream_index')->get()->getResultArray();
        $this->assertSame(['video', 'audio', 'subtitle'], array_column($streams, 'kind'));
        $this->assertSame(['h264', 'aac', 'subrip'], array_column($streams, 'codec'));

        $subtitle = $this->db->table('subtitles')->get()->getRowArray();
        $this->assertSame(['embedded', 'subrip', 'fr', true, false, true], [
            $subtitle['source'], $subtitle['format'], $subtitle['language'], Flag::is($subtitle['is_text']), Flag::is($subtitle['is_forced']), Flag::is($subtitle['is_sdh']),
        ]);

        $this->assertSame([(int) $row['id']], $this->announcedIds('added'));
        $this->assertNotNull($this->db->table('libraries')->get()->getRowArray()['last_scanned_at']);
    }

    public function testUnchangedSecondScanReprocessesNothing(): void
    {
        $this->file('movies/One.mkv');
        $this->file('movies/Two/Two.mkv');
        $this->file('movies/Two/Two.en.srt', 'subtitle');
        $this->file('movies/broken.mkv', 'corrupt');
        $library = $this->library();
        $this->scan($library);
        $before = $this->catalog();

        $summary = $this->scan($library);

        $this->assertSame([], $this->prober->probed);
        $this->assertSame([], $this->parser->parsed);
        $this->assertSame([], $this->announced);
        $this->assertSame($before, $this->catalog());
        $this->assertSame([3, 0, 0, 0, 0, 0], [
            $summary->seen, $summary->added, $summary->changed, $summary->moved, $summary->missing, $summary->errors,
        ]);
    }

    public function testProcessesOnlyNewAndChangedFiles(): void
    {
        $this->file('movies/Same.mkv');
        $changed = $this->file('movies/Changed.mkv');
        $touched = $this->file('movies/Touched.mkv');
        $library = $this->library();
        $this->scan($library);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->rows());

        file_put_contents($changed, 'a longer, different video');
        touch($touched, time() - 60);
        $this->file('movies/New.mkv');
        $summary = $this->scan($library);

        $this->assertEqualsCanonicalizing(['Changed.mkv', 'Touched.mkv', 'New.mkv'], array_map(basename(...), $this->prober->probed));
        // A name that did not change is not read again.
        $this->assertSame(['New.mkv'], $this->parser->parsed);
        $this->assertSame([1, 2], [$summary->added, $summary->changed]);
        $this->assertSame([(int) $this->rows()['New.mkv']['id']], $this->announcedIds('added'));
        $this->assertEqualsCanonicalizing([$ids['Changed.mkv'], $ids['Touched.mkv']], $this->announcedIds('changed'));
    }

    public function testFullScanReadsEverythingAgain(): void
    {
        $this->file('movies/One.mkv');
        $this->file('movies/Two.mkv');
        $this->file('movies/Three.mkv');
        $library = $this->library();
        $this->scan($library);

        $this->scan($library, ScanKind::Full);

        $this->assertCount(3, $this->prober->probed);
        $this->assertCount(3, $this->parser->parsed);
        $this->assertCount(3, $this->announcedIds('changed'));
        $this->assertSame(3, $this->db->table('subtitles')->countAllResults());
    }

    public function testCorruptFileIsRecordedWithoutStoppingTheScan(): void
    {
        $this->file('movies/a.mkv');
        $broken = $this->file('movies/b.mkv', 'corrupt data');
        $this->file('movies/c.mkv');
        $this->file('movies/d.mkv');
        $library = $this->library();

        $summary = $this->scan($library);

        $this->assertSame(ScanStatus::Completed, $summary->status);
        $this->assertSame(1, $summary->errors);
        $rows = $this->rows();
        $this->assertSame(['present', 'error', 'present', 'present'], array_column($rows, 'status'));
        $this->assertSame('FFprobe: invalid data', $rows['b.mkv']['last_error']);
        $this->assertNotNull($rows['b.mkv']['parsed']);
        $this->assertSame(9, $this->db->table('media_streams')->countAllResults());
        $this->assertStringContainsString('b.mkv', $this->db->table('scan_runs')->get()->getRowArray()['message']);

        // Repaired: the change is noticed and the error cleared.
        file_put_contents($broken, 'repaired video');
        $this->scan($library);

        $this->assertSame(['present', null], [$this->rows()['b.mkv']['status'], $this->rows()['b.mkv']['last_error']]);
    }

    public function testAFileThatBecomesCorruptLosesItsStreams(): void
    {
        $path    = $this->file('movies/a.mkv');
        $library = $this->library();
        $this->scan($library);

        file_put_contents($path, 'corrupt now');
        $this->scan($library);

        $this->assertSame('error', $this->rows()['a.mkv']['status']);
        $this->assertNull($this->rows()['a.mkv']['duration_ms']);
        $this->assertSame(0, $this->db->table('media_streams')->countAllResults());
        $this->assertSame(0, $this->db->table('subtitles')->countAllResults());
    }

    public function testAnUnusableProberFailsTheScanAndTheNextOneFinishesIt(): void
    {
        $this->file('movies/a.mkv');
        $library                = $this->library();
        $this->prober->unusable = true;

        try {
            $this->scanner()->scan($library->id, ScanKind::Incremental);
            $this->fail('The scan should have failed.');
        } catch (ProcessException) {
        }

        $this->assertSame(['present', null], [$this->rows()['a.mkv']['status'], $this->rows()['a.mkv']['last_error']]);
        $this->assertSame('failed', $this->db->table('scan_runs')->get()->getRowArray()['status']);
        $this->assertNull($this->db->table('libraries')->get()->getRowArray()['last_scanned_at']);

        $this->prober->unusable = false;
        $this->scan($library);

        $this->assertCount(1, $this->prober->probed);
        $this->assertSame([(int) $this->rows()['a.mkv']['id']], $this->announcedIds('added'));
    }

    public function testNamesAreRecognizedLaterWhenTheParserFails(): void
    {
        $this->file('movies/a.mkv');
        $this->file('movies/b.mkv');
        $this->file('movies/c.mkv');
        $library               = $this->library();
        $this->parser->failing = true;

        $summary = $this->scan($library);

        $this->assertSame([ScanStatus::Completed, 1], [$summary->status, $summary->errors]);
        $this->assertSame([null, null, null], array_column($this->rows(), 'parsed'));
        $this->assertSame([], $this->announcedIds('added'));

        $this->parser->failing = false;
        $this->scan($library);

        $this->assertSame([], $this->prober->probed);
        $this->assertCount(3, $this->parser->parsed);
        $this->assertCount(3, $this->announcedIds('added'));
    }

    public function testFollowsExternalSubtitlesOfUnchangedVideos(): void
    {
        $this->file('movies/Film/Film.mkv');
        $forced  = $this->file('movies/Film/Film.en.forced.srt', 'cues');
        $library = $this->library();
        $this->scan($library);

        $this->assertSame([['Film/Film.en.forced.srt', 'srt', 'en', true, false]], $this->externalSubtitles());
        $id = $this->externalRows()[0]['id'];
        $this->db->table('subtitles')->where('id', $id)->update(['cache_status' => 'ready', 'cache_name' => 'x.vtt']);

        $this->file('movies/Film/Subs/German SDH.ass', 'cues');
        $this->scan($library);

        $this->assertSame([], $this->prober->probed);
        $this->assertSame(
            [['Film/Film.en.forced.srt', 'srt', 'en', true, false], ['Film/Subs/German SDH.ass', 'ass', 'de', false, true]],
            $this->externalSubtitles(),
        );
        $this->assertSame([$id, 'ready'], [$this->externalRows()[0]['id'], $this->externalRows()[0]['cache_status']]);

        unlink($forced);
        $this->scan($library);

        $this->assertSame([['Film/Subs/German SDH.ass', 'ass', 'de', false, true]], $this->externalSubtitles());
        $this->assertSame(1, $this->db->table('subtitles')->where('source', 'embedded')->countAllResults());
    }

    public function testNamesThatAreNumbersWork(): void
    {
        $this->file('movies/1917/1917.mkv');
        $this->file('movies/1917/1917.en.srt', 'cues');

        $this->assertSame(0, $this->scan($this->library())->errors);
        $this->assertSame([['1917/1917.en.srt', 'srt', 'en', false, false]], $this->externalSubtitles());
    }

    public function testDoesNothingForADisabledOrUnknownLibrary(): void
    {
        $library = $this->library();
        $this->db->table('libraries')->update(['enabled' => false]);

        $this->assertNull($this->scanner()->scan($library->id, ScanKind::Incremental));
        $this->assertNull($this->scanner()->scan(999, ScanKind::Incremental));
        $this->assertSame(0, $this->db->table('scan_runs')->countAllResults());
    }

    /**
     * @return list<string>
     */
    private function sortedPaths(): array
    {
        $paths = array_keys($this->rows());
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function externalRows(): array
    {
        return $this->db->table('subtitles')->where('source', 'external')->orderBy('relative_path')->get()->getResultArray();
    }

    /**
     * @return list<array{string, string, string|null, bool, bool}> Path, format, language, forced, SDH.
     */
    private function externalSubtitles(): array
    {
        return array_map(
            static fn (array $row): array => [$row['relative_path'], $row['format'], $row['language'], Flag::is($row['is_forced']), Flag::is($row['is_sdh'])],
            $this->externalRows(),
        );
    }
}
