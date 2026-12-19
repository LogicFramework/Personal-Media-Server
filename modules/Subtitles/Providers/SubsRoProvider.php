<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Http\HttpClient;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Http\HttpResponse;
use Modules\Subtitles\Services\LanguageCodes;
use Modules\Subtitles\Services\ZipReader;

/**
 * Subs.ro's official API v1.0 (https://subs.ro/api), docs/ARCHITECTURE.md ADR-17.
 * The key travels in the `X-Subs-Api-Key` header, never in a URL.
 *
 * Its answers carry no season, episode or release name: a show's results are
 * mostly season packs, so an episode is chosen from the archive by the
 * numbers in the file names, and a result is kept for an episode only when its
 * title or description names the right season (or no season at all).
 */
final class SubsRoProvider implements SubtitleProvider
{
    public const NAME = 'subsro';

    public const API_HOST = 'api.subs.ro';

    /** The subtitle's number: all the client ever sends back. */
    private const REFERENCE = '#^[0-9]{1,12}$#D';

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
        return $this->config->subsroApiKey !== '';
    }

    public function search(SubtitleQuery $query): array
    {
        $this->assertConfigured();

        $language = LanguageCodes::subsro($query->language)
            ?? throw new SubtitleProviderException(SubtitleProviderException::UNSUPPORTED, 'Subs.ro does not list this language.');

        $path = $query->tmdbId !== null ? 'tmdbid/' . $query->tmdbId : 'title/' . rawurlencode($query->title);
        $url  = 'https://' . self::API_HOST . '/v1.0/search/' . $path . '?' . http_build_query(['language' => $language], '', '&', PHP_QUERY_RFC3986);

        return $this->candidates($this->decode($this->request($url, $this->config->maxResponseBytes)->body), $query);
    }

    public function download(SubtitleCandidate $candidate): ProviderFile
    {
        if ($candidate->provider !== self::NAME || preg_match(self::REFERENCE, $candidate->reference) !== 1) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'Not a Subs.ro subtitle.');
        }

        $response = $this->request('https://' . self::API_HOST . '/v1.0/subtitle/' . $candidate->reference . '/download', $this->config->maxDownloadBytes);
        $accept   = $candidate->season !== null && $candidate->episode !== null
            ? fn (string $name): bool => self::namesEpisode($name, $candidate->season, $candidate->episode)
            : null;

        return $this->zip->firstSubtitle($response->body, self::FORMATS, $this->config->maxArchiveEntries, $this->config->maxSubtitleBytes, $accept);
    }

    /** Whether a file name holds the numbers of the episode: S02E05, 2x05, S02.E05. */
    public static function namesEpisode(string $name, int $season, int $episode): bool
    {
        $pattern = '/(?<![0-9])(?:s0*' . $season . '[ ._-]?e0*' . $episode . '|0*' . $season . 'x0*' . $episode . ')(?![0-9])/i';

        return preg_match($pattern, $name) === 1;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<SubtitleCandidate>
     */
    private function candidates(array $data, SubtitleQuery $query): array
    {
        $wanted = LanguageCodes::subsro($query->language);
        $found  = [];

        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $row['id'] ?? null;

            if (! is_int($id) || preg_match(self::REFERENCE, (string) $id) !== 1) {
                continue;
            }

            if (is_string($row['language'] ?? null) && strcasecmp($row['language'], (string) $wanted) !== 0) {
                continue;
            }

            $kind = $row['type'] ?? null;

            if ($kind !== null && $kind !== ($query->isEpisode() ? 'series' : 'movie')) {
                continue;
            }

            $title       = $this->text($row['title'] ?? '');
            $description = $this->text($row['description'] ?? '');

            if ($query->isEpisode() && ! $this->mayHoldEpisode($title . ' ' . $description, (int) $query->season)) {
                continue;
            }

            $release = $this->text($description === '' ? $title : $title . ' - ' . $description);
            $found[] = new SubtitleCandidate(
                self::NAME,
                (string) $id,
                $query->language,
                $release,
                preg_match('/\b(?:sdh|hearing)\b/i', $release) === 1,
                $query->season,
                $query->episode,
                $this->score($release, $query),
            );
        }

        usort($found, static fn (SubtitleCandidate $a, SubtitleCandidate $b): int => $b->score <=> $a->score);

        return array_slice($found, 0, $this->config->maxResults);
    }

    /** A text that names other seasons only is not for this one; one that names none might be. */
    private function mayHoldEpisode(string $text, int $season): bool
    {
        if (preg_match_all('/\b(?:sezon(?:ul)?|season|s)\s*0*([0-9]{1,2})\b/iu', $text, $named) < 1) {
            return true;
        }

        return in_array($season, array_map('intval', $named[1]), true);
    }

    private function score(string $release, SubtitleQuery $query): int
    {
        $words = static fn (string $text): array => array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return count(array_intersect($words($release), $words($query->fileName ?? ''))) * 10;
    }

    /** Text from the internet: bounded, valid UTF-8, no control characters. */
    private function text(mixed $value): string
    {
        $text = is_string($value) ? mb_scrub($value, 'UTF-8') : '';

        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? ''), 0, 200, 'UTF-8');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(string $body): array
    {
        $data = json_decode($body, true);

        if (! is_array($data)) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'Subs.ro sent an answer that is not JSON.');
        }

        return $data;
    }

    private function request(string $url, int $maxBytes): HttpResponse
    {
        try {
            $response = $this->http->get($url, ['Accept' => 'application/json, application/octet-stream', 'X-Subs-Api-Key' => $this->config->subsroApiKey], $maxBytes);
        } catch (HttpException $e) {
            throw new SubtitleProviderException(
                $e->reason === HttpException::TOO_LARGE ? SubtitleProviderException::INVALID : SubtitleProviderException::UNAVAILABLE,
                $e->getMessage(),
            );
        }

        return match (true) {
            $response->status === 200                             => $response,
            $response->status === 401, $response->status === 403 => throw new SubtitleProviderException(SubtitleProviderException::UNAUTHORIZED, 'Subs.ro refused the request (HTTP ' . $response->status . ').'),
            $response->status === 429                             => throw new SubtitleProviderException(SubtitleProviderException::RATE_LIMITED, 'Subs.ro limit reached (HTTP 429).'),
            // A title it does not know is an empty answer (validate: the spec lists 400 and 404 for bad input only).
            $response->status === 404                             => new HttpResponse(200, '{}'),
            default                                               => throw new SubtitleProviderException(SubtitleProviderException::UNAVAILABLE, 'Subs.ro answered HTTP ' . $response->status . '.'),
        };
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new SubtitleProviderException(SubtitleProviderException::NOT_CONFIGURED, 'No Subs.ro API key is configured (pms.subsroApiKey).');
        }
    }
}
