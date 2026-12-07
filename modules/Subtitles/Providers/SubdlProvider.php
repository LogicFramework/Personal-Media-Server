<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Http\HttpClient;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Services\LanguageCodes;
use Modules\Subtitles\Services\ZipReader;

/**
 * SubDL's official API (https://subdl.com/api-doc), docs/ARCHITECTURE.md ADR-021.
 * A free key is enough; the operator's own key is used for this server only.
 * Downloads are anonymous ZIP files from dl.subdl.com.
 *
 * The URLs hold the API key: nothing here logs or reports a URL.
 */
final class SubdlProvider implements SubtitleProvider
{
    public const NAME = 'subdl';

    public const API_HOST      = 'api.subdl.com';
    public const DOWNLOAD_HOST = 'dl.subdl.com';

    /** The path of a subtitle ZIP file. Nothing else is ever requested from the download host. */
    private const REFERENCE = '#^/subtitle/[0-9A-Za-z_-]{1,64}\.zip$#D';

    /** Wanted subtitle formats inside the archive, best first. */
    private const FORMATS = ['srt', 'vtt', 'ass', 'ssa'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Subtitles $config,
        private readonly ZipReader $zip = new ZipReader(),
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function isConfigured(): bool
    {
        return $this->config->subdlApiKey !== '';
    }

    public function search(SubtitleQuery $query): array
    {
        $this->assertConfigured();

        $parameters = [
            'api_key'      => $this->config->subdlApiKey,
            'languages'    => LanguageCodes::subdl($query->language),
            'type'         => $query->isEpisode() ? 'tv' : 'movie',
            'subs_per_page' => 30,
        ];

        if ($query->tmdbId !== null) {
            $parameters['tmdb_id'] = $query->tmdbId;
        } else {
            $parameters['film_name'] = $query->title;
        }

        if ($query->isEpisode()) {
            $parameters['season_number']  = $query->season;
            $parameters['episode_number'] = $query->episode;
            // Season packs would need the right episode picked out of them.
            $parameters['full_season'] = 0;
        } elseif ($query->year !== null) {
            $parameters['year'] = $query->year;
        }

        $response = $this->request('https://' . self::API_HOST . '/api/v1/subtitles?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), $this->config->maxResponseBytes);

        return $this->candidates($this->decode($response->body), $query);
    }

    public function download(SubtitleCandidate $candidate): ProviderFile
    {
        if ($candidate->provider !== self::NAME || preg_match(self::REFERENCE, $candidate->reference) !== 1) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'Not a SubDL subtitle.');
        }

        $response = $this->request('https://' . self::DOWNLOAD_HOST . $candidate->reference, $this->config->maxDownloadBytes);

        return $this->zip->firstSubtitle($response->body, self::FORMATS, $this->config->maxArchiveEntries, $this->config->maxSubtitleBytes);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<SubtitleCandidate>
     */
    private function candidates(array $data, SubtitleQuery $query): array
    {
        if (($data['status'] ?? false) !== true) {
            $error = is_string($data['error'] ?? null) ? $data['error'] : '';

            if (preg_match('/api.?key|unauthor|forbidden/i', $error) === 1) {
                throw new SubtitleProviderException(SubtitleProviderException::UNAUTHORIZED, 'SubDL did not accept the API key.');
            }

            if (preg_match('/limit|quota|too many/i', $error) === 1) {
                throw new SubtitleProviderException(SubtitleProviderException::RATE_LIMITED, 'SubDL limit reached.');
            }

            // A title it does not know is an empty answer, not a failure (validate the wording).
            return [];
        }

        $wanted = LanguageCodes::subdl($query->language);
        $found  = [];

        foreach (is_array($data['subtitles'] ?? null) ? $data['subtitles'] : [] as $row) {
            if (! is_array($row) || ! is_string($row['url'] ?? null) || preg_match(self::REFERENCE, $row['url']) !== 1) {
                continue;
            }

            $language = $row['language'] ?? $row['lang'] ?? null;

            // Nothing said: the search asked for this language alone.
            if (is_string($language) && strcasecmp($language, $wanted) !== 0) {
                continue;
            }

            if (($row['full_season'] ?? false) === true) {
                continue;
            }

            $release = $this->text($row['release_name'] ?? $row['name'] ?? '');
            $season  = is_int($row['season'] ?? null) ? $row['season'] : null;
            $episode = is_int($row['episode'] ?? null) ? $row['episode'] : null;

            if ($query->isEpisode() && ($season !== null && $season !== $query->season || $episode !== null && $episode !== $query->episode)) {
                continue;
            }

            $hearing = ($row['hi'] ?? false) === true;
            $found[] = new SubtitleCandidate(self::NAME, $row['url'], $query->language, $release, $hearing, $season, $episode, $this->score($release, $hearing, $query));
        }

        usort($found, static fn (SubtitleCandidate $a, SubtitleCandidate $b): int => $b->score <=> $a->score);

        return array_slice($found, 0, $this->config->maxResults);
    }

    /** Release names are compared with the file name: more shared words, better. */
    private function score(string $release, bool $hearingImpaired, SubtitleQuery $query): int
    {
        $words = static fn (string $text): array => array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $score = count(array_intersect($words($release), $words($query->fileName ?? ''))) * 10;

        return $score + ($hearingImpaired ? 0 : 1);
    }

    /** Text from the internet: bounded, valid UTF-8, no control characters. */
    private function text(mixed $value): string
    {
        $text = is_string($value) ? mb_scrub($value, 'UTF-8') : '';

        return mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $text) ?? ''), 0, 200, 'UTF-8');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(string $body): array
    {
        $data = json_decode($body, true);

        if (! is_array($data)) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'SubDL sent an answer that is not JSON.');
        }

        return $data;
    }

    private function request(string $url, int $maxBytes): \Modules\Subtitles\Http\HttpResponse
    {
        try {
            $response = $this->http->get($url, ['Accept' => 'application/json, application/zip'], $maxBytes);
        } catch (HttpException $e) {
            throw new SubtitleProviderException(
                $e->reason === HttpException::TOO_LARGE ? SubtitleProviderException::INVALID : SubtitleProviderException::UNAVAILABLE,
                $e->getMessage(),
            );
        }

        return match (true) {
            $response->status === 200                         => $response,
            $response->status === 401, $response->status === 403 => throw new SubtitleProviderException(SubtitleProviderException::UNAUTHORIZED, 'SubDL refused the request (HTTP ' . $response->status . ').'),
            $response->status === 429                         => throw new SubtitleProviderException(SubtitleProviderException::RATE_LIMITED, 'SubDL limit reached (HTTP 429).'),
            default                                           => throw new SubtitleProviderException(SubtitleProviderException::UNAVAILABLE, 'SubDL answered HTTP ' . $response->status . '.'),
        };
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new SubtitleProviderException(SubtitleProviderException::NOT_CONFIGURED, 'No SubDL API key is configured (pms.subdlApiKey).');
        }
    }
}
