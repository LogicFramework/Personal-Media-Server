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
use Modules\Sources\Repositories\DatabaseHostLedger;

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
}
