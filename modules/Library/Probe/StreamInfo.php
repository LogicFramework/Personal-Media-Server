<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

/**
 * One stream, with the fields of the media_streams table (docs/DATABASE.md).
 */
final readonly class StreamInfo
{
    public function __construct(
        public int $index,
        public StreamKind $kind,
        public string $codec,
        public ?string $profile = null,
        public ?int $level = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?int $bitDepth = null,
        public ?float $frameRate = null,
        public ?HdrFormat $hdrFormat = null,
        public ?int $channels = null,
        public ?string $language = null,
        public ?string $label = null,
        public bool $isDefault = false,
        public bool $isForced = false,
        public bool $isHearingImpaired = false,
        public ?bool $isTextSubtitle = null,
    ) {
    }
}
