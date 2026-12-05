<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

enum TrackAction: string
{
    case Copy      = 'copy';
    case Transcode = 'transcode';
}
