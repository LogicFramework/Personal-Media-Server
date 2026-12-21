<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

use RuntimeException;

/**
 * An NFO file that cannot be used. The reason is stored and shown to administrators.
 */
final class NfoException extends RuntimeException
{
    public const TOO_LARGE = 'too_large';

    /** It declares a document type: refused, so that no entity is ever expanded or loaded. */
    public const DTD = 'dtd';

    /** Neither an NFO document nor the address of a record. */
    public const NOT_NFO = 'not_nfo';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('NFO file not used: ' . $reason);
    }
}
