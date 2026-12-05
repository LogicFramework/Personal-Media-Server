<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

enum ContinueKind: string
{
    case Resume = 'resume';
    case NextUp = 'next';
}
