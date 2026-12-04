<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class VideoStream
{
    public string $codec;
    public ?string $profile;

    /**
     * @param ?int    $level     In tenths, see CodecLevel
     * @param ?string $hdrFormat Null for SDR
     */
    public function __construct(
        public int $index,
        string $codec,
        ?string $profile = null,
        public ?int $level = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?int $bitDepth = null,
        public ?string $hdrFormat = null,
        public bool $isDefault = false,
    ) {
        $this->codec   = CodecName::codec($codec);
        $this->profile = CodecName::profile($profile);
    }

    public function isHdr(): bool
    {
        return $this->hdrFormat !== null;
    }
}
