<?php

declare(strict_types=1);

namespace Modules\Library\Tests\Support;

use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Pms;
use Config\Services;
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
use Modules\Library\Scan\ScanKind;
use Modules\Library\Scan\ScanSummary;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryService;
use Modules\Library\Subtitles\ExternalSubtitleFinder;
use Modules\Library\Support\MediaRoots;

/**
 * A SQLite catalog and a throwaway media root with the key "main".
 */
abstract class LibraryTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace;
    protected TemporaryDirectory $media;
    protected string $root;
    protected FakeProber $prober;
    protected FakeParser $parser;
    protected LibraryService $libraries;

    /** What the setting pms.readNfo says (REC-08). */
    protected bool $readNfo = true;

    /** @var list<LibraryChanges> */
    protected array $announced = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        $this->root  = $this->media->path . '/root';
        mkdir($this->root);

        config(Pms::class)->mediaRoots = 'main:' . $this->root;
        Services::resetSingle('libraries');
        Services::resetSingle('libraryScanner');
        Services::resetSingle('jobQueue');

        $this->prober    = new FakeProber();
        $this->parser    = new FakeParser();
        $this->libraries = service('libraries');
        $this->announced = [];

        Events::on(LibraryChanges::EVENT, function (LibraryChanges $changes): void {
            $this->announced[] = $changes;
        });
    }

    protected function tearDown(): void
    {
        Events::removeAllListeners(LibraryChanges::EVENT);
        $this->media->remove();

        parent::tearDown();
    }

    protected function scanner(int $batchSize = 100): LibraryScanner
    {
        return new LibraryScanner(
            new LibraryRepository($this->db),
            new MediaFileRepository($this->db),
            new MediaRoots('main:' . $this->root),
            new FolderWalker(new IgnoreRules(['*.partial.*', 'extras/*'], 1000)),
            new Fingerprinter(),
            $this->prober,
            $this->parser,
            new ExternalSubtitleFinder(),
            $batchSize,
            new NfoDiscovery(new NfoRepository($this->db), new NfoParser(), $this->readNfo),
        );
    }

    /** @param list<int> $acceptEmpty folder ids */
    protected function scan(Library $library, ScanKind $kind = ScanKind::Incremental, array $acceptEmpty = []): ScanSummary
    {
        $this->announced      = [];
        $this->prober->probed = [];
        $this->parser->parsed = [];
        $summary              = $this->scanner(2)->scan($library->id, $kind, $acceptEmpty);
        $this->assertNotNull($summary);

        return $summary;
    }

    /**
     * A file below the media root, last modified well in the past.
     */
    protected function file(string $relative, ?string $content = null, int $age = 3600): string
    {
        $path = $this->media->file('root/' . $relative, $content ?? 'video ' . $relative);
        touch($path, time() - $age);

        return $path;
    }

    protected function library(string $folder = 'movies', string $name = 'Movies'): Library
    {
        if (! is_dir($this->root . '/' . $folder)) {
            mkdir($this->root . '/' . $folder, recursive: true);
        }

        $library = $this->libraries->create($name, LibraryKind::Movies);
        $this->libraries->addFolder($library->id, 'main', $folder);

        return $library;
    }

    /**
     * @return array<string, array<string, mixed>> media_files rows by relative path
     */
    protected function rows(): array
    {
        return array_column($this->db->table('media_files')->orderBy('id')->get()->getResultArray(), null, 'relative_path');
    }

    /**
     * Everything the catalog knows, to show that a scan left it alone.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function catalog(): array
    {
        $catalog = [];

        foreach (['media_files', 'media_streams', 'subtitles'] as $table) {
            $catalog[$table] = $this->db->table($table)->orderBy('id')->get()->getResultArray();
        }

        return $catalog;
    }

    /**
     * @return list<int> The ids announced in one list of the change events, over all of them.
     */
    protected function announcedIds(string $list): array
    {
        $ids = array_merge([], ...array_map(static fn (LibraryChanges $c): array => $c->{$list}, $this->announced));
        sort($ids);

        return $ids;
    }
}
