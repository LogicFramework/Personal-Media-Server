<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * One subtitle a provider offers. Everything in it comes from the internet and
 * is only ever shown as text.
 */
final readonly class SubtitleCandidate
{
    /**
     * @param string $reference provider specific: for SubDL the path of the ZIP file
     */
    public function __construct(
        public string $provider,
        public string $reference,
        public string $language,
        public string $release,
        public bool $hearingImpaired,
        public ?int $season = null,
        public ?int $episode = null,
        public int $score = 0,
    ) {
    }

    /** Stable and short: what a client sends back to choose this subtitle. */
    public function id(): string
    {
        return substr(hash('sha256', $this->provider . "\n" . $this->reference), 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['id' => $this->id()] + get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['provider'] ?? ''),
            (string) ($data['reference'] ?? ''),
            (string) ($data['language'] ?? ''),
            (string) ($data['release'] ?? ''),
            (bool) ($data['hearingImpaired'] ?? false),
            isset($data['season']) ? (int) $data['season'] : null,
            isset($data['episode']) ? (int) $data['episode'] : null,
            (int) ($data['score'] ?? 0),
        );
    }
}
