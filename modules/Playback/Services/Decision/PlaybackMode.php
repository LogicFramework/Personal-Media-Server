<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** How a file is delivered, in preference order (PLY-02). */
enum PlaybackMode: string
{
    case Direct         = 'direct';
    case Remux          = 'remux';
    case AudioTranscode = 'audio_transcode';
    case VideoTranscode = 'video_transcode';
    case Unplayable     = 'unplayable';
}
