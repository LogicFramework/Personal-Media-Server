<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

/**
 * What a profile said about a movie, show or person. A person is only liked or disliked;
 * "hidden" keeps a suggested title away without saying anything about taste.
 */
enum TitleMark: string
{
    case Like    = 'like';
    case Dislike = 'dislike';
    case Hidden  = 'hidden';
}
