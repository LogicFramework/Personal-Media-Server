<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use RuntimeException;

/**
 * Why a correction was not made.
 */
final class CorrectionException extends RuntimeException
{
    /**
     * @param string   $errorCode a key below Catalog.correction.errors
     * @param int|null $titleId   with "taken": the title that already is the record
     */
    public function __construct(public readonly string $errorCode, public readonly ?int $titleId = null)
    {
        parent::__construct(lang('Catalog.correction.errors.' . $errorCode));
    }
}
