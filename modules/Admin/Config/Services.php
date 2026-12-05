<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Config\Encryption;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Admin\Health\Checks\BinariesCheck;
use Modules\Admin\Health\Checks\DatabaseCheck;
use Modules\Admin\Health\Checks\DirectoriesCheck;
use Modules\Admin\Health\Checks\DiskSpaceCheck;
use Modules\Admin\Health\Checks\GuessItCheck;
use Modules\Admin\Health\Checks\MediaRootsCheck;
use Modules\Admin\Health\Checks\PhpCheck;
use Modules\Admin\Health\Checks\ProcessesCheck;
use Modules\Admin\Health\Checks\TmdbCheck;
use Modules\Admin\Health\Doctor;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\PhpRuntime;
use Modules\Admin\Services\HealthReports;
use Modules\Admin\Services\ServerSettings;
use Modules\Jobs\Config\Jobs;
use Modules\Library\Config\Library;
use Modules\Library\Support\MediaRoots;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Playback\Config\Services as PlaybackServices;
use Psr\Log\NullLogger;

class Services extends BaseService
{
    /** CLI only: it runs external programs. */
    public static function doctor(bool $getShared = true): Doctor
    {
        if ($getShared) {
            return static::getSharedInstance('doctor');
        }

        $pms       = config(Pms::class);
        $library   = config(Library::class);
        $processes = service('processRunner');
        $php       = new PhpRuntime();
        $files     = new FileAccess();
        $connect   = static fn () => Database::connect();
        $roots     = new MediaRoots($pms->mediaRoots);

        $mediaPaths = array_map(
            static fn (int|string $key): string => (string) $roots->configuredPath((string) $key, ''),
            $roots->keys(),
        );

        return new Doctor(
            [
                new PhpCheck($php),
                new DatabaseCheck($connect),
                new BinariesCheck($processes, $pms->ffmpegPath, $library->ffprobePath, $library->pythonPath, $pms->setprivPath),
                new GuessItCheck($processes, $library->pythonPath, $library->guessitScript),
                new DirectoriesCheck($files, $php, WRITEPATH, $pms->cachePath, $mediaPaths),
                new MediaRootsCheck($files, $pms->mediaRoots),
                new DiskSpaceCheck($files, WRITEPATH, $pms->cachePath),
                new TmdbCheck(self::tmdbProbe()),
                new ProcessesCheck($connect, PlaybackServices::supervisorLock(), config(Jobs::class)),
            ],
            self::secrets(),
        );
    }

    /** The health result recorded by the worker; safe for PHP-FPM. */
    public static function healthReports(bool $getShared = true): HealthReports
    {
        if ($getShared) {
            return static::getSharedInstance('healthReports');
        }

        return new HealthReports(Database::connect(), service('jobQueue'));
    }

    public static function serverSettings(bool $getShared = true): ServerSettings
    {
        if ($getShared) {
            return static::getSharedInstance('serverSettings');
        }

        return new ServerSettings(service('auditLog'));
    }

    /** A TMDB client that gives up quickly, or null without a token. */
    private static function tmdbProbe(): ?TmdbClient
    {
        $config = clone config(Metadata::class);

        if ($config->tmdbToken === '') {
            return null;
        }

        $config->maxAttempts    = 1;
        $config->timeoutSeconds = 10.0;

        // The client's warnings would only repeat the result in the log.
        return new TmdbClient(AppServices::curlrequest(getShared: false), $config, new NullLogger());
    }

    /**
     * @return list<string>
     */
    private static function secrets(): array
    {
        $database = config(Database::class);

        return [
            config(Metadata::class)->tmdbToken,
            (string) ($database->{$database->defaultGroup}['password'] ?? ''),
            (string) config(Encryption::class)->key,
        ];
    }
}
