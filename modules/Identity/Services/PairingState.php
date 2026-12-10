<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * Why a pairing gives no token (yet).
 */
enum PairingState
{
    case Pending;
    case Denied;
    case Expired;
}
