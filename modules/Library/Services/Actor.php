<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * The account on whose behalf something is done.
 */
final readonly class Actor
{
    public function __construct(
        public int $userId,
        public bool $isAdmin,
    ) {
    }
}
