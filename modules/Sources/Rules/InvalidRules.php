<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use RuntimeException;

/**
 * A rule set that is not valid, with every reason found.
 */
final class InvalidRules extends RuntimeException
{
    /**
     * @param list<string> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The rules are not valid: ' . implode('; ', array_slice($errors, 0, 5)));
    }
}
