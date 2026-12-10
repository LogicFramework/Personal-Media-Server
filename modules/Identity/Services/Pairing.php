<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use SensitiveParameter;

/**
 * A started pairing, as the television gets it. Only hashes of the codes are
 * stored, so this is the one chance to hand them out.
 */
final readonly class Pairing
{
    public function __construct(
        #[SensitiveParameter]
        public string $deviceCode,
        #[SensitiveParameter]
        public string $userCode,
        public int $expiresIn,
        public int $interval,
    ) {
    }
}
