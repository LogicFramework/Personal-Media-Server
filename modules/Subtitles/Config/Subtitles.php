<?php

declare(strict_types=1);

namespace Modules\Subtitles\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Settings of the Subtitles module. Override in .env as `subtitles.<property>`;
 * the credentials use the documented names `pms.subdlApiKey` and `pms.subsroApiKey`.
 */
class Subtitles extends BaseConfig
{
    /** SubDL API key (a free key is enough; docs/ARCHITECTURE.md ADR-021). Never log it. */
    public string $subdlApiKey = '';

    /** Subs.ro API key, from the account page of subs.ro (ADR-17). Never log it. */
    public string $subsroApiKey = '';

    public float $connectTimeoutSeconds = 5.0;

    public float $timeoutSeconds = 20.0;

    /** A larger search answer is given up while it arrives. */
    public int $maxResponseBytes = 2_097_152;

    /** A larger download (a ZIP file) is given up while it arrives. */
    public int $maxDownloadBytes = 5_242_880;

    /** A larger subtitle file inside a download is refused. */
    public int $maxSubtitleBytes = 2_097_152;

    /** Entries looked at in a ZIP file; more are refused. */
    public int $maxArchiveEntries = 200;

    /** Results kept and shown per search. */
    public int $maxResults = 20;

    /** Results of a search are reused this long. */
    public int $resultsCacheSeconds = 43_200;

    /** A failed search is not repeated sooner than this. */
    public int $failureCacheSeconds = 300;

    /** Provider requests the server makes per hour in all (SubDL's free key allows 2,000 a day). */
    public int $searchesPerHour = 60;

    /** Downloads the server makes per hour in all (SubDL allows 300 a day per address without a paid key). */
    public int $downloadsPerHour = 30;

    public function __construct()
    {
        parent::__construct();

        if ($this->subdlApiKey === '') {
            // The underscore form is for real environment variables (Compose).
            $this->subdlApiKey = (string) env('pms.subdlApiKey', env('pms_subdlApiKey', ''));
        }

        if ($this->subsroApiKey === '') {
            $this->subsroApiKey = (string) env('pms.subsroApiKey', env('pms_subsroApiKey', ''));
        }

        $this->subdlApiKey  = trim($this->subdlApiKey);
        $this->subsroApiKey = trim($this->subsroApiKey);
    }

    /**
     * Keeps the credential out of var_dump() and debugging tools.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $values = get_object_vars($this);

        $values['subdlApiKey']  = $this->subdlApiKey === '' ? '' : '[redacted]';
        $values['subsroApiKey'] = $this->subsroApiKey === '' ? '' : '[redacted]';

        return $values;
    }
}
