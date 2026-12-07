<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * What a provider is asked for: a movie, or one episode of a show.
 */
final readonly class SubtitleQuery
{
    /**
     * @param string      $language ISO 639-1 (or "pt-BR"), as stored in the profile
     * @param string|null $fileName name of the video file, to rank releases
     */
    public function __construct(
        public string $title,
        public ?int $year,
        public ?int $season,
        public ?int $episode,
        public ?int $tmdbId,
        public string $language,
        public ?string $fileName = null,
    ) {
    }

    public function isEpisode(): bool
    {
        return $this->season !== null && $this->episode !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): ?int => isset($data[$key]) ? (int) $data[$key] : null;

        return new self(
            (string) ($data['title'] ?? ''),
            $int('year'),
            $int('season'),
            $int('episode'),
            $int('tmdbId'),
            (string) ($data['language'] ?? ''),
            isset($data['fileName']) ? (string) $data['fileName'] : null,
        );
    }
}
