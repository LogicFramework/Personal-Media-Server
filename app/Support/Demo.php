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

    /** Linked from the banner of every page. */
    public const SOURCE_URL = 'https://github.com/LogicFramework/Personal-Media-Server';

    /** Where the demo's films come from and under which licenses. */
    public const CREDITS_URL = self::SOURCE_URL . '/blob/main/deploy/demo/CREDITS.md';

    public static function on(): bool
    {
        return config(Pms::class)->demo;
    }
}
