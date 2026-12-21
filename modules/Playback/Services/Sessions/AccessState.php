<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

/** Whether the owner of a session may still use it. */
enum AccessState
{
    case Allowed;

    /** The permission is gone: the session is revoked and stays so. */
    case Lost;

    /** The file cannot be served at this moment, for example because it was moved. */
    case Unavailable;
}
