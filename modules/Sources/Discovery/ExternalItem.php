<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use DateTimeImmutable;

/**
 * Something a source published: a movie, a show, a season or an episode. Only
 * what the source said; matching against the library comes later.
 */
final class ExternalItem
{
    public const MOVIE   = 'movie';
    public const SHOW    = 'show';
    public const SEASON  = 'season';
    public const EPISODE = 'episode';

    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $canonicalUrl,
        public readonly ?int $seasonNumber = null,
        public readonly ?int $episodeNumber = null,
        public readonly ?DateTimeImmutable $publishedAt = null,
        public readonly ?string $enclosureUrl = null,
        /** The source's own identifier when it has one; else the canonical URL is the key. */
        public readonly ?string $guid = null,
    ) {
    }

    public function key(): string
    {
        return hash('sha256', $this->guid ?? $this->canonicalUrl);
    }
}
