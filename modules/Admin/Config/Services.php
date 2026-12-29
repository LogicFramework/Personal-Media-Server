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
use Modules\Admin\Health\Checks\BackupCheck;
use Modules\Admin\Health\Checks\DiskSpaceCheck;
use Modules\Admin\Health\Checks\GuessItCheck;
use Modules\Admin\Health\Checks\MediaRootsCheck;
use Modules\Admin\Health\Checks\OpenBasedirCheck;
use Modules\Admin\Health\Checks\PhpCheck;
use Modules\Admin\Health\Checks\ProcessesCheck;
use Modules\Admin\Health\Checks\TmdbCheck;
use Modules\Admin\Health\Checks\TranscodeCheck;
use Modules\Admin\Health\Doctor;
use Modules\Admin\Health\DirectoryFixer;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\PhpRuntime;
use Modules\Admin\Services\AccountAdministration;
use Modules\Admin\Services\AdminAlerts;
use Modules\Admin\Services\Announcements;
use Modules\Admin\Services\LibraryReport;
use Modules\Admin\Services\StorageReport;
use Modules\Admin\Services\ServerResources;
use Modules\Admin\Services\ViewingReport;
use Modules\Admin\Services\Activity;
use Modules\Admin\Services\HealthReports;
use Modules\Admin\Services\Import\HistoryMatcher;
use Modules\Admin\Services\Import\SourceHttp;
use Modules\Admin\Services\Import\WatchImportRunner;
use Modules\Admin\Services\Import\WatchImports;
use Modules\Admin\Services\IntegrationKey;
use Modules\Admin\Services\NotificationSender;
use Modules\Admin\Services\NotificationTargets;
use Modules\Admin\Services\JobControl;
use Modules\Admin\Services\Overview;
use Modules\Admin\Services\ServerSettings;
use Modules\Admin\Services\PlaybackChecks;
use Modules\Admin\Services\ScanTrigger;
use Modules\Admin\Services\Reachability;
use Modules\Admin\Services\SetupChecklist;
use Modules\Admin\Services\TmdbSetup;
use Modules\Admin\Services\UpdateBridge;
use Modules\Admin\Services\UpdateChecker;
use Modules\Jobs\Config\Jobs;
use Modules\Library\Config\Library;
use Modules\Library\Support\MediaRoots;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\BoundedCurlRequest;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Playback\Config\Services as PlaybackServices;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Psr\Log\NullLogger;

class Services extends BaseService
{
    public static function serverResources(bool $getShared = true): ServerResources
    {
        if ($getShared) {
            return static::getSharedInstance('serverResources');
        }

        $pms   = config(Pms::class);
        $roots = new MediaRoots($pms->mediaRoots);
        $disks = [];

        foreach ($roots->keys() as $key) {
            $disks[(string) $key] = (string) $roots->configuredPath((string) $key, '');
        }

        $disks['data'] = rtrim(WRITEPATH, '/\\');

        if ($pms->cachePath !== '') {
            $disks['cache'] = $pms->cachePath;
        }

        $sizes = ['database' => (string) (config(Database::class)->default['database'] ?? '')];

        if ($pms->cachePath !== '') {
            $sizes['artwork']   = rtrim($pms->cachePath, '/') . '/artwork';
            $sizes['subtitles'] = rtrim($pms->cachePath, '/') . '/subtitles';
        }

        // Where the all-in-one image keeps its backups. A PHP that may not look outside its own folders (open_basedir) says no.
        try {
            $backups = is_dir('/backup');
        } catch (\Throwable) {
            $backups = false;
        }

        if ($backups) {
            $sizes['backups'] = '/backup';
        }

        return new ServerResources($disks, $sizes, PlaybackServices::hlsCache(), PlaybackServices::streamMonitor());
    }

    public static function viewingReport(bool $getShared = true): ViewingReport
    {
        return $getShared ? static::getSharedInstance('viewingReport') : new ViewingReport(Database::connect());
    }

    public static function libraryReport(bool $getShared = true): LibraryReport
    {
        return $getShared ? static::getSharedInstance('libraryReport') : new LibraryReport(Database::connect());
    }

    public static function storageReport(bool $getShared = true): StorageReport
    {
        return $getShared ? static::getSharedInstance('storageReport') : new StorageReport(Database::connect());
    }

    public static function adminAlerts(bool $getShared = true): AdminAlerts
    {
        if ($getShared) {
            return static::getSharedInstance('adminAlerts');
        }

        return new AdminAlerts(
            static::serverResources(),
            service('jobMonitor'),
            static::healthReports(),
            static::updateChecker(),
            service('mailTransport'),
            service('mailSettings'),
            service('accounts'),
            service('members'),
        );
    }

    public static function updateChecker(bool $getShared = true): UpdateChecker
    {
        if ($getShared) {
            return static::getSharedInstance('updateChecker');
        }

        return new UpdateChecker();
    }

    public static function updateBridge(bool $getShared = true): UpdateBridge
    {
        if ($getShared) {
            return static::getSharedInstance('updateBridge');
        }

        return new UpdateBridge(service('auditLog'));
    }

    public static function accountAdministration(bool $getShared = true): AccountAdministration
    {
        if ($getShared) {
            return static::getSharedInstance('accountAdministration');
        }

        return new AccountAdministration(
            service('accounts'),
            service('libraries'),
            service('folderGrants'),
            PlaybackServices::grants(),
        );
    }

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

        // What the web PHP must be allowed to look at, named as in the settings
        // so that a recorded result reads the same in every language.
        $needed = ['app' => rtrim(ROOTPATH, '/')];

        if ($pms->cachePath !== '') {
            $needed['pms.cachePath'] = $pms->cachePath;
        }

        foreach ($roots->keys() as $key) {
            $needed['pms.mediaRoots ' . $key] = (string) $roots->configuredPath((string) $key, '');
        }

        return new Doctor(
            [
                new PhpCheck($php),
                new OpenBasedirCheck($files, $php, $needed, FCPATH . '.user.ini', ROOTPATH . '.user.ini'),
                new DatabaseCheck($connect),
                new BinariesCheck($processes, $pms->ffmpegPath, $library->ffprobePath, $library->pythonPath, $pms->setprivPath),
                new GuessItCheck($processes, $library->pythonPath, $library->guessitScript),
                new TranscodeCheck($processes, PlaybackServices::ffmpegCommand(), static function (): TranscodeSettings {
                    // The worker lives long; the settings are cached for its life.
                    AppServices::resetSingle('settings');

                    return TranscodeSettings::current();
                }),
                new DirectoriesCheck($files, $php, WRITEPATH, $pms->cachePath, $mediaPaths),
                new MediaRootsCheck($files, $pms->mediaRoots),
                new DiskSpaceCheck($files, WRITEPATH, $pms->cachePath),
                new BackupCheck($files, $pms->backupStatusPath),
                new TmdbCheck(self::tmdbProbe()),
                new ProcessesCheck($connect, PlaybackServices::supervisorLock(), config(Jobs::class)),
            ],
            self::secrets(),
        );
    }

    /** What `pms:doctor --fix` may change: missing directories only. */
    public static function directoryFixer(bool $getShared = true): DirectoryFixer
    {
        if ($getShared) {
            return static::getSharedInstance('directoryFixer');
        }

        $pms   = config(Pms::class);
        $roots = new MediaRoots($pms->mediaRoots);

        return new DirectoryFixer(
            WRITEPATH,
            $pms->cachePath,
            array_map(static fn (int|string $key): string => (string) $roots->configuredPath((string) $key, ''), $roots->keys()),
        );
    }

    /** What the server is doing now: processes, running and waiting jobs, library progress. */
    public static function activity(bool $getShared = true): Activity
    {
        if ($getShared) {
            return static::getSharedInstance('activity');
        }

        return new Activity(
            Database::connect(),
            new ProcessesCheck(static fn () => Database::connect(), PlaybackServices::supervisorLock(), config(Jobs::class)),
            config(Jobs::class),
        );
    }

    public static function overview(bool $getShared = true): Overview
    {
        if ($getShared) {
            return static::getSharedInstance('overview');
        }

        return new Overview(
            static::setupChecklist(),
            static::healthReports(),
            service('jobMonitor'),
            service('accounts'),
            PlaybackServices::streamMonitor(),
        );
    }

    public static function playbackChecks(bool $getShared = true): PlaybackChecks
    {
        if ($getShared) {
            return static::getSharedInstance('playbackChecks');
        }

        return new PlaybackChecks(service('jobQueue'), service('auditLog'));
    }

    public static function jobControl(bool $getShared = true): JobControl
    {
        if ($getShared) {
            return static::getSharedInstance('jobControl');
        }

        return new JobControl(service('jobQueue'), service('jobMonitor'), static::activity(), service('auditLog'));
    }

    /** The health result recorded by the worker; safe for PHP-FPM. */
    public static function setupChecklist(bool $getShared = true): SetupChecklist
    {
        if ($getShared) {
            return static::getSharedInstance('setupChecklist');
        }

        return new SetupChecklist(service('libraries'), static::healthReports());
    }

    public static function healthReports(bool $getShared = true): HealthReports
    {
        if ($getShared) {
            return static::getSharedInstance('healthReports');
        }

        return new HealthReports(Database::connect(), service('jobQueue'), service('auditLog'));
    }

    public static function serverSettings(bool $getShared = true): ServerSettings
    {
        if ($getShared) {
            return static::getSharedInstance('serverSettings');
        }

        return new ServerSettings(service('auditLog'));
    }

    /** The key Sonarr, Radarr or a script asks for a scan with (ADM-08). */
    public static function integrationKey(bool $getShared = true): IntegrationKey
    {
        if ($getShared) {
            return static::getSharedInstance('integrationKey');
        }

        return new IntegrationKey(service('auditLog'));
    }

    public static function scanTrigger(bool $getShared = true): ScanTrigger
    {
        if ($getShared) {
            return static::getSharedInstance('scanTrigger');
        }

        return new ScanTrigger(service('libraries'), new MediaRoots(config(Pms::class)->mediaRoots));
    }

    /** Where news is sent: ntfy topics and webhooks (ADM-09). */
    public static function notificationTargets(bool $getShared = true): NotificationTargets
    {
        if ($getShared) {
            return static::getSharedInstance('notificationTargets');
        }

        return new NotificationTargets(Database::connect(), service('auditLog'));
    }

    /** Worker only: it sends over the network. */
    public static function notificationSender(bool $getShared = true): NotificationSender
    {
        if ($getShared) {
            return static::getSharedInstance('notificationSender');
        }

        return new NotificationSender();
    }

    public static function announcements(bool $getShared = true): Announcements
    {
        if ($getShared) {
            return static::getSharedInstance('announcements');
        }

        return new Announcements(static::notificationTargets(), service('jobQueue'), service('notifications'));
    }

    /** Imports of watch history from Jellyfin, Emby or Plex (ADM-10); safe for PHP-FPM. */
    public static function watchImports(bool $getShared = true): WatchImports
    {
        if ($getShared) {
            return static::getSharedInstance('watchImports');
        }

        return new WatchImports(Database::connect(), service('jobQueue'), service('auditLog'));
    }

    /** Worker only: it reads the other server over the network. */
    public static function importHttp(bool $getShared = true): SourceHttp
    {
        if ($getShared) {
            return static::getSharedInstance('importHttp');
        }

        return new SourceHttp();
    }

    /** Worker only. */
    public static function watchImportRunner(bool $getShared = true): WatchImportRunner
    {
        if ($getShared) {
            return static::getSharedInstance('watchImportRunner');
        }

        return new WatchImportRunner(
            static::watchImports(),
            new HistoryMatcher(service('catalogMetadata'), service('titleFacts'), service('catalog')),
            service('watchProgress'),
            service('accounts'),
            service('profiles'),
        );
    }

    /** Who can reach this server; the certificate of Caddy's own authority is in its data folder. */
    public static function reachability(bool $getShared = true): Reachability
    {
        if ($getShared) {
            return static::getSharedInstance('reachability');
        }

        $data = getenv('XDG_DATA_HOME');

        return new Reachability(
            config('App')->baseURL,
            config(Pms::class)->castPrivateCertificate,
            (is_string($data) && $data !== '' ? $data : '/data/caddy/data') . '/caddy/pki/authorities/local/root.crt',
        );
    }

    public static function tmdbSetup(bool $getShared = true): TmdbSetup
    {
        if ($getShared) {
            return static::getSharedInstance('tmdbSetup');
        }

        return new TmdbSetup(service('auditLog'), static function (string $token): void {
            $config                 = clone config(Metadata::class);
            $config->tmdbToken      = $token;
            $config->maxAttempts    = 1;
            $config->timeoutSeconds = 10.0;

            (new TmdbClient(BoundedCurlRequest::create($config->maxResponseBytes), $config, new NullLogger()))->get('authentication');
        });
    }

    /** A TMDB client that gives up quickly, or null without a token. */
    private static function tmdbProbe(): ?TmdbClient
    {
        $config = clone config(Metadata::class);

        if ($config->token() === '') {
            return null;
        }

        $config->maxAttempts    = 1;
        $config->timeoutSeconds = 10.0;

        // The client's warnings would only repeat the result in the log.
        return new TmdbClient(BoundedCurlRequest::create($config->maxResponseBytes), $config, new NullLogger());
    }

    /**
     * @return list<string>
     */
    private static function secrets(): array
    {
        $database = config(Database::class);

        return [
            config(Metadata::class)->token(),
            (string) ($database->{$database->defaultGroup}['password'] ?? ''),
            (string) config(Encryption::class)->key,
        ];
    }
}
