<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {
    }
}
