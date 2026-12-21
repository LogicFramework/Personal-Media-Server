<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/** What encodes converted video. */
enum VideoEncoder: string
{
    case Software = 'software';

    /** Intel (Quick Sync) and AMD graphics, through VAAPI. */
    case Vaapi = 'vaapi';

    case Nvenc = 'nvenc';
}
