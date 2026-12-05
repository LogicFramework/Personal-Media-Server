<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class AudioStream
{
    public string $codec;

    public function __construct(
        public int $index,
        string $codec,
        public int $channels = 2,
        public bool $isDefault = false,
        public ?string $language = null,
    ) {
        $this->codec = CodecName::codec($codec);
    }
}
