<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

enum SubtitleFormat: string
{
    case Srt    = 'srt';
    case Vtt    = 'vtt';
    case Ass    = 'ass';
    case Ssa    = 'ssa';
    case VobSub = 'vobsub';
    case Pgs    = 'pgs';

    /** Image formats can only be shown by burning them into the video. */
    public function isText(): bool
    {
        return $this !== self::VobSub && $this !== self::Pgs;
    }
}
