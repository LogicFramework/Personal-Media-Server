<?php

declare(strict_types=1);

namespace Modules\Activity\Events;

/**
 * A profile marked a title or person, changed its wanted list, or finished watching a title:
 * what is suggested to it may change. Announced after the change is written.
 */
final readonly class TasteChanged
{
    public const EVENT = 'activity_taste_changed';

    public function __construct(public int $profileId)
    {
    }
}
