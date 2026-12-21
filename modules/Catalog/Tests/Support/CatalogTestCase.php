<?php

declare(strict_types=1);

namespace Modules\Catalog\Tests\Support;

use CodeIgniter\Events\Events;
use Config\Services;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Services\Worker;
use Modules\Library\Events\LibraryChanges;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Nfo\NfoDiscovery;
use Modules\Library\Nfo\NfoParser;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Repositories\NfoRepository;
use Modules\Library\Scan\Fingerprinter;
use Modules\Library\Scan\FolderWalker;
use Modules\Library\Scan\IgnoreRules;
use Modules\Library\Scan\LibraryScanner;
use Modules\Library\Services\Library;
use Modules\Library\Subtitles\ExternalSubtitleFinder;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * Scans of a throwaway media folder with the real GuessIt, followed by the jobs
 * the catalog queues in answer, as a worker would run them.
 */
abstract class CatalogTestCase extends LibraryTestCase
{
    protected function setUp(): void
    {
        // Other tests take every listener away: register the module's own again.
        Events::removeAllListeners(LibraryChanges::EVENT);

        parent::setUp();

        foreach (['jobQueue', 'fileMatching', 'catalogLinker', 'filenameParser'] as $name) {
            Services::resetSingle($name);
        }

        require ROOTPATH . 'modules/Catalog/Config/Events.php';
    }

    protected function scanner(int $batchSize = 100): LibraryScanner
    {
        return new LibraryScanner(
            new LibraryRepository($this->db),
            new MediaFileRepository($this->db),
            new MediaRoots('main:' . $this->root),
            new FolderWalker(new IgnoreRules([], 0)),
            new Fingerprinter(),
            $this->prober,
            service('filenameParser'),
            new ExternalSubtitleFinder(),
            $batchSize,
            new NfoDiscovery(new NfoRepository($this->db), new NfoParser(), $this->readNfo),
        );
    }

    protected function shows(string $folder = 'tv', string $name = 'Shows'): Library
    {
        if (! is_dir($this->root . '/' . $folder)) {
            mkdir($this->root . '/' . $folder, recursive: true);
        }

        $library = $this->libraries->create($name, LibraryKind::Shows);
        $this->libraries->addFolder($library->id, 'main', $folder);

        return $library;
    }

    /** Scans, then runs every queued job. */
    protected function catalogue(Library $library): void
    {
        $this->scan($library);
        $this->runJobs();
    }

    /** @param list<string> $queues */
    protected function runJobs(array $queues = ['default']): void
    {
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        while (($outcome = $worker->runNext($queues, static fn (): bool => false)) !== null) {
            $this->assertSame(JobStatus::Done, $outcome->status, 'A catalog job failed. ' . json_encode($this->db->query('SELECT type, error FROM jobs ORDER BY id DESC LIMIT 2')->getResultArray()));
        }
    }

    /**
     * What the catalog says about movies and episodes, readably.
     *
     * @return array<string, list<string>> file names, with part and version, by title
     */
    protected function titles(): array
    {
        $rows = $this->db->query(
            "SELECT t.kind, t.name, t.year, t.season_number, t.episode_number,
                    p.name AS show_name, p.year AS show_year, f.relative_path, tf.part_number, tf.version_label
             FROM titles AS t
             LEFT JOIN titles AS s ON s.id = t.parent_id
             LEFT JOIN titles AS p ON p.id = s.parent_id
             LEFT JOIN title_files AS tf ON tf.title_id = t.id
             LEFT JOIN media_files AS f ON f.id = tf.media_file_id
             WHERE t.kind IN ('movie', 'episode')
             ORDER BY COALESCE(p.sort_name, t.sort_name), COALESCE(p.year, t.year), t.season_number, t.episode_number, f.relative_path",
        )->getResultArray();
        $titles = [];

        foreach ($rows as $row) {
            $label = $row['kind'] === 'movie'
                ? $row['name'] . ' (' . ($row['year'] ?? '-') . ')'
                : $row['show_name'] . ' (' . ($row['show_year'] ?? '-') . ') S' . $row['season_number'] . 'E' . $row['episode_number'];
            $titles[$label] ??= [];

            if ($row['relative_path'] !== null) {
                $titles[$label][] = $row['relative_path'] . ' #' . $row['part_number']
                    . ($row['version_label'] === null ? '' : ' [' . $row['version_label'] . ']');
            }
        }

        return $titles;
    }

    protected function titleId(string $name, string $kind = 'movie'): int
    {
        $row = $this->db->table('titles')->where(['name' => $name, 'kind' => $kind])->get()->getRowArray();
        $this->assertNotNull($row, "No {$kind} named {$name}.");

        return (int) $row['id'];
    }

    /**
     * Everything the catalog tables hold, to show that something left them alone.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function links(): array
    {
        return [
            'titles'      => $this->db->table('titles')->orderBy('id')->get()->getResultArray(),
            'title_files' => $this->db->table('title_files')->orderBy('title_id')->orderBy('media_file_id')->get()->getResultArray(),
        ];
    }

    /**
     * @return array<string, string> match_status by relative path
     */
    protected function states(): array
    {
        return array_map(static fn (array $row): string => $row['match_status'], $this->rows());
    }
}
