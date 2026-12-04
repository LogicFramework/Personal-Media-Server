<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use SensitiveParameter;

/**
 * What the visitor offers to act on a protected profile: its PIN or the account password.
 */
final readonly class Proof
{
    public function __construct(
        #[SensitiveParameter]
        public string $pin = '',
        #[SensitiveParameter]
        public string $password = '',
        public string $address = '0.0.0.0',
    ) {
    }
}
