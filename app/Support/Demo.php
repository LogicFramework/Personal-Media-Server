<?php

declare(strict_types=1);

namespace App\Support;

use Config\Pms;

/**
 * The public read-only demo (PMS_DEMO=1): off by default and switched only by
 * the environment, never from the web.
 */
final class Demo
{
    /** The account visitors sign in with. */
    public const USERNAME = 'demo';

    public static function on(): bool
    {
        return config(Pms::class)->demo;
    }
}
