<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Grants;

/** The token is available only here, at creation time. */
final readonly class IssuedGrant
{
    public function __construct(
        public string $id,
        public string $token,
        public int $expiresAt,
    ) {
    }
}
