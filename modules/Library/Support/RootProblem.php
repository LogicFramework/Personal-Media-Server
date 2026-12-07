<?php

declare(strict_types=1);

namespace Modules\Library\Support;

/** Why a configured media root cannot be used. The values name the messages. */
enum RootProblem: string
{
    case Blocked    = 'rootBlocked';
    case Missing    = 'rootMissing';
    case Unreadable = 'rootUnreadable';
}
