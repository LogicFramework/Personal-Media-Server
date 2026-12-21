<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Pms;
use Modules\Library\Probe\FfprobeProber;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Markers\MediaMarkers;
use Modules\Library\Nfo\NfoDiscovery;
use Modules\Library\Nfo\NfoParser;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Recognition\FilenameParser;
use Modules\Library\Recognition\GuessItFilenameParser;
use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Repositories\NfoRepository;
use Modules\Library\Scan\Fingerprinter;
use Modules\Library\Scan\FolderWalker;
use Modules\Library\Scan\IgnoreRules;
use Modules\Library\Scan\LibraryScanner;
use Modules\Library\Services\ClosedGate;
use Modules\Library\Services\FileChecks;
use Modules\Library\Services\FileGate;
use Modules\Library\Services\FileMatching;
use Modules\Library\Services\FolderAccess;
use Modules\Library\Services\FolderGrants;
use Modules\Library\Services\LibraryAccess;
use Modules\Library\Services\LibrarySharing;
use Modules\Library\Services\LibraryService;
use Modules\Library\Services\MediaDetails;
use Modules\Library\Services\PlayableFiles;
use Modules\Library\Services\ScanHistory;
use Modules\Library\Subtitles\ExternalSubtitleFinder;
use Modules\Library\Support\MediaRoots;

class Services extends BaseService
{
    public static function scanHistory(bool $getShared = true): ScanHistory
    {
        if ($getShared) {
            return static::getSharedInstance('scanHistory');
        }

        return new ScanHistory(Database::connect());
    }

    public static function processRunner(bool $getShared = true): ProcessRunner
    {
        if ($getShared) {
            return static::getSharedInstance('processRunner');
        }

        return new NativeProcessRunner();
    }

    public static function mediaProber(bool $getShared = true): MediaProber
    {
        if ($getShared) {
            return static::getSharedInstance('mediaProber');
        }

        $config = config(Library::class);

        return new FfprobeProber(static::processRunner(), $config->ffprobePath, $config->probeTimeoutSeconds);
    }

    public static function filenameParser(bool $getShared = true): FilenameParser
    {
        if ($getShared) {
            return static::getSharedInstance('filenameParser');
        }

        $config = config(Library::class);

        return new GuessItFilenameParser(
            static::processRunner(),
            new GuessItResultMapper(),
            $config->pythonPath,
            $config->guessitScript,
        );
    }

    public static function externalSubtitleFinder(bool $getShared = true): ExternalSubtitleFinder
    {
        if ($getShared) {
            return static::getSharedInstance('externalSubtitleFinder');
        }

        return new ExternalSubtitleFinder();
    }

    public static function libraries(bool $getShared = true): LibraryService
    {
        if ($getShared) {
            return static::getSharedInstance('libraries');
        }

        $db = Database::connect();

        return new LibraryService(
            new LibraryRepository($db),
            new MediaFileRepository($db),
            new MediaRoots(config(Pms::class)->mediaRoots),
            service('jobQueue'),
        );
    }

    public static function fileChecks(bool $getShared = true): FileChecks
    {
        if ($getShared) {
            return static::getSharedInstance('fileChecks');
        }

        $config = config(Pms::class);

        return new FileChecks(Database::connect(), static::processRunner(), new MediaRoots($config->mediaRoots), $config->ffmpegPath);
    }

    public static function mediaMarkers(bool $getShared = true): MediaMarkers
    {
        if ($getShared) {
            return static::getSharedInstance('mediaMarkers');
        }

        $config = config(Pms::class);

        return new MediaMarkers(Database::connect(), static::processRunner(), new MediaRoots($config->mediaRoots), $config->ffmpegPath);
    }

    public static function fileMatching(bool $getShared = true): FileMatching
    {
        if ($getShared) {
            return static::getSharedInstance('fileMatching');
        }

        $db = Database::connect();

        return new FileMatching(new MediaFileRepository($db), new GuessItResultMapper(), new NfoRepository($db));
    }

    public static function libraryAccess(bool $getShared = true): LibraryAccess
    {
        if ($getShared) {
            return static::getSharedInstance('libraryAccess');
        }

        $db = Database::connect();

        return new LibraryAccess(
            static::libraries(),
            new LibraryRepository($db),
            new MediaFileRepository($db),
            new AccessRepository($db),
            static::folderAccess(),
            service('auditLog'),
            service('jobQueue'),
            static::fileGate(),
        );
    }

    public static function folderAccess(bool $getShared = true): FolderAccess
    {
        if ($getShared) {
            return static::getSharedInstance('folderAccess');
        }

        $db = Database::connect();

        return new FolderAccess(
            new AccessRepository($db),
            new LibraryRepository($db),
            new MediaRoots(config(Pms::class)->mediaRoots),
            service('accounts'),
        );
    }

    public static function folderGrants(bool $getShared = true): FolderGrants
    {
        if ($getShared) {
            return static::getSharedInstance('folderGrants');
        }

        $db = Database::connect();

        return new FolderGrants(new AccessRepository($db), new LibraryRepository($db), static::folderAccess(), service('accounts'), service('auditLog'));
    }

    public static function librarySharing(bool $getShared = true): LibrarySharing
    {
        if ($getShared) {
            return static::getSharedInstance('librarySharing');
        }

        $db = Database::connect();

        return new LibrarySharing(static::libraryAccess(), new AccessRepository($db), new LibraryRepository($db), service('accounts'), service('auditLog'));
    }

    /** What Catalog registered to tell which files an age limit leaves playable. */
    public static function fileGate(bool $getShared = true): FileGate
    {
        if ($getShared) {
            return static::getSharedInstance('fileGate');
        }

        $class = config(Library::class)->fileGate;

        return $class !== '' && is_subclass_of($class, FileGate::class) ? new $class() : new ClosedGate();
    }

    public static function mediaDetails(bool $getShared = true): MediaDetails
    {
        if ($getShared) {
            return static::getSharedInstance('mediaDetails');
        }

        return new MediaDetails(Database::connect());
    }

    public static function playableFiles(bool $getShared = true): PlayableFiles
    {
        if ($getShared) {
            return static::getSharedInstance('playableFiles');
        }

        return new PlayableFiles(static::libraryAccess(), static::mediaDetails(), static::folderAccess());
    }

    /** CLI only: it runs FFprobe and GuessIt. */
    public static function libraryScanner(bool $getShared = true): LibraryScanner
    {
        if ($getShared) {
            return static::getSharedInstance('libraryScanner');
        }

        $config = config(Library::class);
        $db     = Database::connect();

        return new LibraryScanner(
            new LibraryRepository($db),
            new MediaFileRepository($db),
            new MediaRoots(config(Pms::class)->mediaRoots),
            new FolderWalker(new IgnoreRules($config->ignorePatterns, $config->sampleMaxBytes)),
            new Fingerprinter(),
            static::mediaProber(),
            static::filenameParser(),
            static::externalSubtitleFinder(),
            $config->scanBatchSize,
            new NfoDiscovery(new NfoRepository($db), new NfoParser(), $config->readNfo),
        );
    }
}
