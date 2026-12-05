<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class SubtitleOutput
{
    public function __construct(
        public int $subtitleId,
        public SubtitleDelivery $delivery,
    ) {
    }
}
