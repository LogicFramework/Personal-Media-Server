<?php

declare(strict_types=1);

namespace Modules\Library\Tests\Support;

use Closure;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Process\ProcessRunner;

final class FakeProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, input: string}> */
    public array $calls = [];

    /**
     * @param Closure(list<string>, string): ProcessResult $respond
     */
    public function __construct(private readonly Closure $respond)
    {
    }

    public static function returning(ProcessResult $result): self
    {
        return new self(static fn (): ProcessResult => $result);
    }

    public function run(
        array $command,
        string $input = '',
        float $timeoutSeconds = 60.0,
        int $maxOutputBytes = 16_777_216,
    ): ProcessResult {
        $this->calls[] = ['command' => $command, 'input' => $input];

        return ($this->respond)($command, $input);
    }
}
