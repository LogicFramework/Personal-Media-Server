<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * What the DeviceService::REVOKED event carries: the framework types a listener
 * as taking one argument.
 */
final readonly class DeviceRevoked
{
    public function __construct(
        public int $userId,
        public int $deviceId,
    ) {
    }
}
