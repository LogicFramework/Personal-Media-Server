<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * What the files of a movie or of an episode must hold (BRW-05). Everything
 * asked for is looked for in one file: a 4K version without the wanted
 * subtitles beside a 1080p one with them is no match.
 */
final readonly class StreamFilter
{
    /** Picture classes, best first, as the pages name them. */
    public const RESOLUTIONS = ['4k' => '4K', '1080p' => '1080p', '720p' => '720p', 'sd' => 'SD'];

    /**
     * @param string|null $resolution       a key of RESOLUTIONS
     * @param string|null $audioLanguage    ISO 639 code, as the probe stores it
     * @param string|null $subtitleLanguage ISO 639 code, without a region
     */
    public function __construct(
        public ?string $resolution = null,
        public ?string $audioLanguage = null,
        public ?string $subtitleLanguage = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->resolution === null && $this->audioLanguage === null && $this->subtitleLanguage === null;
    }
}
