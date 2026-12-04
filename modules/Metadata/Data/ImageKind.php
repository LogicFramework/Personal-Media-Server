<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/**
 * The image kinds of the `images` table (docs/DATABASE.md).
 */
enum ImageKind: string
{
    case Poster   = 'poster';
    case Backdrop = 'backdrop';
    case Still    = 'still';
    case Portrait = 'portrait';

    /**
     * TMDB size used when downloading a local copy.
     */
    public function size(): string
    {
        return match ($this) {
            self::Poster   => 'w500',
            self::Backdrop => 'w1280',
            self::Still    => 'w300',
            self::Portrait => 'h632',
        };
    }
}
