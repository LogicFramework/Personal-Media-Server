<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;

/**
 * GuessIt can be imported by the configured Python, and the batch script that
 * scans call is there.
 */
final class GuessItCheck implements HealthCheck
{
    private const TIMEOUT_SECONDS = 30.0;
    private const MAX_OUTPUT      = 65536;

    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly string $pythonPath,
        private readonly string $scriptPath,
    ) {
    }

    public function label(): string
    {
        return 'GuessIt';
    }

    public function run(): array
    {
        $name = Text::of('Admin.doctor.guessit.script');

        return [
            $this->import(),
            is_file($this->scriptPath) && is_readable($this->scriptPath)
                ? CheckResult::ok($name, $this->scriptPath)
                : CheckResult::failed($name, Text::of('Admin.doctor.guessit.noScript', [$this->scriptPath])),
        ];
    }

    private function import(): CheckResult
    {
        // -I keeps the current directory off the module path; -B writes no bytecode.
        $command = [$this->pythonPath, '-I', '-B', '-c', 'import guessit; print(guessit.__version__)'];

        try {
            $result = $this->processes->run($command, timeoutSeconds: self::TIMEOUT_SECONDS, maxOutputBytes: self::MAX_OUTPUT);
        } catch (ProcessException) {
            return CheckResult::failed($this->label(), Text::of('Admin.doctor.binaries.unusable', [$this->pythonPath]));
        }

        if ($result->succeeded()) {
            return CheckResult::ok($this->label(), trim($result->stdout));
        }

        // A traceback ends with the line that says what went wrong.
        $lines = preg_split('/\R/', trim($result->stderr)) ?: [''];

        return CheckResult::failed($this->label(), Text::of('Admin.doctor.guessit.noImport', [(string) end($lines)]));
    }
}
