<?php

declare(strict_types=1);

namespace Modules\Sources\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Settings of the optional Sources module (docs/EXTERNAL-SOURCES.md). Override in
 * .env as `sources.<property>`. Disabled by default: until an operator turns the
 * switch on, the module registers no routes, no jobs or schedules and makes no
 * outbound request.
 */
class Sources extends BaseConfig
{
    /** The module switch. Set by the operator in the environment, never from a page. */
    public bool $enabled = false;

    /**
     * Downloads and import (EXT-13). Off unless the operator turns it on, and even then only for
     * sources an administrator authorized. A download needs `importRoot`, the one folder the
     * module may create files in; `stagingPath` is where a file waits until it is checked
     * (it defaults to writable/sources/staging) and must be outside every media root.
     */
    public bool $downloadsEnabled = false;

    public string $importRoot = '';

    public string $stagingPath = '';

    /** The largest single file, the room all imported files may take together, and the free space that must stay. */
    public int $maxDownloadBytes = 4_294_967_296;

    public int $downloadQuotaBytes = 53_687_091_200;

    public int $minFreeBytes = 5_368_709_120;

    /** Identifies the server to sources, without personal data. */
    public string $userAgent = 'PersonalMediaServer/0.1';

    public float $connectTimeoutSeconds = 5.0;

    public float $timeoutSeconds = 20.0;

    /** Money AI requests may cost in a calendar month, in the providers' currency. Zero until the administrator sets it. */
    public float $aiMonthlyBudget = 0.0;

    public int $aiMonthlyRequests = 200;

    public int $aiMonthlyTokens = 2_000_000;

    public int $aiRequestsPerSourcePerDay = 10;

    /** A request whose input would be larger is not sent. */
    public int $aiMaxInputTokens = 30_000;

    public int $aiMaxOutputTokens = 4_000;

    public function __construct()
    {
        parent::__construct();

        // The underscore form is for real environment variables (Compose).
        $value = env('sources_enabled');

        if ($value !== null) {
            $this->enabled = filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        $downloads = env('sources_downloads_enabled');

        if ($downloads !== null) {
            $this->downloadsEnabled = filter_var($downloads, FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['importRoot' => 'sources_import_root', 'stagingPath' => 'sources_staging_path'] as $property => $name) {
            if (is_string($path = env($name)) && $path !== '') {
                $this->{$property} = $path;
            }
        }
    }
}
