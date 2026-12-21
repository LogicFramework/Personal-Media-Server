<?php

declare(strict_types=1);

namespace Modules\Metadata\Config;

use CodeIgniter\Config\BaseConfig;
use Modules\Metadata\Services\TmdbTokenStore;

/**
 * Settings of the Metadata module. Override in .env as `metadata.<property>`;
 * the credential uses the documented name `pms.tmdbToken`.
 */
class Metadata extends BaseConfig
{
    /** TMDB "API Read Access Token", sent as a bearer header. Never log it. */
    public string $tmdbToken = '';

    /** ISO 639-1 language with an optional ISO 3166-1 region (MET-05). */
    public string $language = 'en-US';

    /**
     * ISO 3166-1 country whose content ratings are kept (PRO-05), such as "RO"; where TMDB has
     * none for it, the United States'. Empty: the region of `$language`, otherwise US.
     */
    public string $ratingCountry = '';

    public string $apiBaseUrl = 'https://api.themoviedb.org/3/';

    public string $imageBaseUrl = 'https://image.tmdb.org/t/p/';

    public float $connectTimeoutSeconds = 5.0;

    public float $timeoutSeconds = 15.0;

    /** Total tries for one request when TMDB is unreachable, failing or rate limiting. */
    public int $maxAttempts = 3;

    /** A longer requested wait is not slept through; the caller reschedules instead. */
    public int $maxRetryWaitSeconds = 10;

    /** A larger answer of the API is given up while it arrives. */
    public int $maxResponseBytes = 10_485_760;

    /** A larger picture is refused. */
    public int $maxImageBytes = 10_485_760;

    /** Wait before asking again when TMDB is unreachable. */
    public int $outageWaitSeconds = 300;

    /** What was fetched longer ago than this is fetched again (MET-04). */
    public int $refreshAfterDays = 150;

    /** What could not be refreshed by this age is deleted. At most 180: TMDB allows six months. */
    public int $expireAfterDays = 175;

    /** Written only through TmdbTokenStore: the token typed in the browser, encrypted. */
    public string $tmdbTokenSealed = '';

    /** Minimum score (0 to 1) for a match to be applied without review. */
    public float $autoMatchScore = 0.9;

    /** Minimum lead over the second candidate for a match to be applied without review. */
    public float $autoMatchMargin = 0.1;

    public function __construct()
    {
        parent::__construct();

        if ($this->tmdbToken === '') {
            // The underscore form is for real environment variables (Compose).
            $this->tmdbToken = (string) env('pms.tmdbToken', env('pms_tmdbToken', ''));
        }

        $this->tmdbToken = trim($this->tmdbToken);
        // A setting cannot allow more than TMDB does.
        $this->expireAfterDays  = max(2, min(180, $this->expireAfterDays));
        $this->refreshAfterDays = max(1, min($this->expireAfterDays - 1, $this->refreshAfterDays));
    }

    /**
     * The other languages of the interface: their titles and summaries are kept beside those
     * of `$language`, from the same answers.
     *
     * @return list<string>
     */
    public function translationLocales(): array
    {
        return array_values(array_diff(config('App')->supportedLocales, [substr($this->language, 0, 2)]));
    }

    /**
     * The country whose content ratings are kept.
     *
     * @param string|null $region the region of `$language`, if it names one
     */
    public function ratingCountry(?string $region): string
    {
        $country = strtoupper(trim($this->ratingCountry));

        if (preg_match('/\A[A-Z]{2}\z/', $country) === 1) {
            return $country;
        }

        return $region !== null && preg_match('/\A[A-Z]{2}\z/', $region) === 1 ? $region : 'US';
    }

    /** The token in use: from .env, otherwise the one saved on the setup page. Empty without one. */
    public function token(): string
    {
        return $this->tmdbToken !== '' ? $this->tmdbToken : TmdbTokenStore::read();
    }

    /**
     * Keeps the credential out of var_dump() and debugging tools.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $values = get_object_vars($this);

        $values['tmdbToken'] = $this->tmdbToken === '' ? '' : '[redacted]';

        return $values;
    }
}
