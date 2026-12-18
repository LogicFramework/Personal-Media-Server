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
    case Logo     = 'logo';

    /**
     * TMDB size used when downloading a local copy.
     */
    public function size(): string
    {
        return match ($this) {
            self::Poster   => 'w500',
            self::Backdrop => 'w1280',
            self::Still    => 'w300',
            // Shown small, beside a name.
            self::Portrait => 'w185',
            self::Logo     => 'w500',
        };
    }
}
