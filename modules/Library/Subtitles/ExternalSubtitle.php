<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

final readonly class ExternalSubtitle
{
    /**
     * @param string $relativePath Relative to the folder of the video, "/" separated.
     *                             For VobSub this is the .idx file; the .sub lies beside it.
     */
    public function __construct(
        public string $relativePath,
        public SubtitleFormat $format,
        public ?string $language = null,
        public bool $isForced = false,
        public bool $isSdh = false,
    ) {
    }
}
