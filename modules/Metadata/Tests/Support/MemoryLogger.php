<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class MemoryLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = "{$level}: {$message} " . json_encode($context);
    }
}
