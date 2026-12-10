<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use SensitiveParameter;

/**
 * A new device with its token. Only a hash of the token is stored, so this is
 * the one chance to hand it to the client.
 */
final readonly class IssuedDevice
{
    public function __construct(
        public Device $device,
        #[SensitiveParameter]
        public string $token,
    ) {
    }
}
