<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

final readonly class DecodedText
{
    public function __construct(
        public string $text,
        public string $encoding,
        public string $reason,
    ) {
    }
}
