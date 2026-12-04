<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

enum SubtitleDelivery: string
{
    case WebVtt = 'webvtt';
    case BurnIn = 'burn_in';
}
