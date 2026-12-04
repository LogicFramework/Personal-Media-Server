<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

use Modules\Library\Process\ProcessException;

/**
 * Recognizes movies and episodes from file and folder names (REC-01/02/03).
 */
interface FilenameParser
{
    /**
     * @template TKey of array-key
     *
     * @param array<TKey, ParseRequest> $requests
     *
     * @return array<TKey, ParsedName> One result per request, with the same keys.
     *
     * @throws ParserException  when the batch as a whole failed.
     * @throws ProcessException when the parser cannot be started.
     */
    public function parseBatch(array $requests): array;
}
