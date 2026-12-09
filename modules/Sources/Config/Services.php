<?php

declare(strict_types=1);

namespace Modules\Sources\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\CurlTransport;
use Modules\Sources\Fetch\DnsResolver;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\HostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Ai\AiGate;
use Modules\Sources\Ai\AiLimits;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\KeyVault;
use Modules\Sources\Analysis\RuleAnalyzer;
use Modules\Sources\Discovery\AdapterRegistry;
use Modules\Sources\Discovery\DiscoveryChain;
use Modules\Sources\Discovery\RulesAdapter;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;
use Modules\Sources\Repositories\DatabaseHostLedger;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Repositories\SourceStateRepository;
use Modules\Sources\Downloads\DownloadPolicy;
use Modules\Sources\Downloads\DownloadRepository;
use Modules\Sources\Downloads\DownloadWorker;
use Modules\Sources\Downloads\ImportRoot;
use Modules\Sources\Scanning\SourceScanner;
use Modules\Sources\Artwork\PosterStore;
use Modules\Sources\Tracking\SeriesTracking;
use Modules\Sources\Tracking\ShowLookup;
use Modules\Sources\Tracking\TrackingRepository;

class Services extends BaseService
{
    public static function sourceHostLedger(bool $getShared = true): HostLedger
    {
        if ($getShared) {
            return static::getSharedInstance('sourceHostLedger');
        }

        return new DatabaseHostLedger(Database::connect());
    }

    /** The only way the module reaches a source. It refuses everything while the module is switched off. */
    public static function sourceFetcher(bool $getShared = true): Fetcher
    {
        if ($getShared) {
            return static::getSharedInstance('sourceFetcher');
        }

        $config = config(Sources::class);

        return new Fetcher(
            new UrlPolicy(),
            new DnsResolver(),
            new AddressGuard(),
            new CurlTransport($config->userAgent, $config->connectTimeoutSeconds, $config->timeoutSeconds),
            static::sourceHostLedger(),
            explode('/', $config->userAgent)[0],
            static fn (): bool => config(Sources::class)->enabled,
            static fn (): int => time(),
            static function (int $seconds): void {
                sleep($seconds);
            },
        );
    }

    /** One scan of one source with its self-healing (T9.8). AI is reached only through the gate. */
    public static function sourceScanner(bool $getShared = true): SourceScanner
    {
        if ($getShared) {
            return static::getSharedInstance('sourceScanner');
        }

        $db        = Database::connect();
        $rules     = new RuleSetRepository($db);
        $providers = new AiProviderRepository($db, new KeyVault(service('encrypter')));
        $gate      = new AiGate($providers, new AiUsageRepository($db), new SourceRepository($db), new AiProviderFactory(), AiLimits::current());

        return new SourceScanner(
            static::sourceFetcher(),
            new DiscoveryChain(new AdapterRegistry([], new RulesAdapter($rules))),
            $rules,
            new ItemRepository($db),
            new SourceStateRepository($db),
            new RuleAnalyzer($gate, $rules),
        );
    }

    /** Followed shows and the status of their episodes (T9.9). */
    public static function sourceTracking(bool $getShared = true): SeriesTracking
    {
        if ($getShared) {
            return static::getSharedInstance('sourceTracking');
        }

        return new SeriesTracking(new TrackingRepository(Database::connect()));
    }

    /** Looks followed shows up on TMDB for their picture and summary. */
    public static function sourceShowLookup(bool $getShared = true): ShowLookup
    {
        if ($getShared) {
            return static::getSharedInstance('sourceShowLookup');
        }

        $cache = config(\Config\Pms::class)->cachePath;

        return new ShowLookup(
            new TrackingRepository(Database::connect()),
            static function (string $name): ?array {
                $provider = service('metadataProvider');
                $words    = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $first    = null;

                // A site adds words of its own to the title ("... Cealalta Mama"): shorten the
                // name from the end until TMDB knows it.
                for ($n = count($words); $n >= 1 && $first === null; $n--) {
                    $first = $provider->searchShows(implode(' ', array_slice($words, 0, $n)))[0] ?? null;
                }

                return $first === null ? null : [
                    'id'         => $first->id,
                    'name'       => $first->name,
                    'year'       => $first->year,
                    'overview'   => $first->overview,
                    'poster_url' => $first->posterPath === null ? null : $provider->imageUrl($first->posterPath, \Modules\Metadata\Data\ImageKind::Poster),
                ];
            },
            static fn (string $url): string => service('artworkDownloader')->download($url),
            $cache === '' ? null : new PosterStore($cache),
        );
    }

    /** One download into the import root (T9.10). */
    public static function sourceDownloads(bool $getShared = true): DownloadWorker
    {
        if ($getShared) {
            return static::getSharedInstance('sourceDownloads');
        }

        $config = config(Sources::class);
        $roots  = [];

        foreach (array_filter(array_map('trim', explode(',', config(\Config\Pms::class)->mediaRoots))) as $pair) {
            $path = explode(':', $pair, 2)[1] ?? '';

            if ($path !== '') {
                $roots[] = $path;
            }
        }

        $db = Database::connect();

        return new DownloadWorker(
            new DownloadRepository($db),
            new SourceRepository($db),
            new DownloadPolicy(static fn (): bool => config(Sources::class)->enabled, static fn (): bool => config(Sources::class)->downloadsEnabled),
            static::sourceFetcher(),
            service('mediaProber'),
            new ImportRoot($config->importRoot, $roots),
            $config->stagingPath !== '' ? $config->stagingPath : WRITEPATH . 'sources/staging',
            $roots,
            $config->maxDownloadBytes,
            $config->downloadQuotaBytes,
            $config->minFreeBytes,
            static fn (string $path): int => (int) (disk_free_space($path) ?: 0),
        );
    }

    /** The vault that seals AI provider keys with the installation key. */
    public static function sourceKeyVault(bool $getShared = true): KeyVault
    {
        if ($getShared) {
            return static::getSharedInstance('sourceKeyVault');
        }

        return new KeyVault(service('encrypter'));
    }
}
