<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Process\ProcessRunner;

/**
 * FFmpeg, FFprobe, Python and setpriv, each asked through the process runner.
 */
final class BinariesCheck implements HealthCheck
{
    public const MINIMUM_FFMPEG = '6.1';
    public const MINIMUM_PYTHON = '3.10';

    private const TIMEOUT_SECONDS = 15.0;
    private const MAX_OUTPUT      = 65536;

    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly string $ffmpegPath,
        private readonly string $ffprobePath,
        private readonly string $pythonPath,
        private readonly string $setprivPath,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.binaries.label');
    }

    public function run(): array
    {
        // The FFmpeg minimum is only proposed (ARCHITECTURE §5): older builds warn.
        return [
            $this->version('FFmpeg', [$this->ffmpegPath, '-version'], '/^ffmpeg version n?(\S+)/', self::MINIMUM_FFMPEG, false),
            $this->version('FFprobe', [$this->ffprobePath, '-version'], '/^ffprobe version n?(\S+)/', self::MINIMUM_FFMPEG, false),
            $this->version('Python', [$this->pythonPath, '--version'], '/^Python (\S+)/', self::MINIMUM_PYTHON, true),
            $this->setpriv(),
        ];
    }

    /**
     * @param list<string> $command
     * @param bool         $required whether a version below the minimum is a failure
     */
    private function version(Text|string $name, array $command, string $pattern, string $minimum, bool $required): CheckResult
    {
        $result = $this->execute($command);

        if ($result === null || ! $result->succeeded()) {
            return CheckResult::failed($name, Text::of('Admin.doctor.binaries.unusable', [$command[0]]));
        }

        if (preg_match($pattern, $result->stdout, $match) !== 1 || preg_match('/^\d+\.\d+/', $match[1], $number) !== 1) {
            return CheckResult::warning($name, Text::of('Admin.doctor.binaries.unknownVersion', [$command[0], $minimum]));
        }

        if (version_compare($number[0], $minimum, '>=')) {
            return CheckResult::ok($name, $match[1]);
        }

        $detail = Text::of('Admin.doctor.tooOld', [$match[1], $minimum]);

        return $required ? CheckResult::failed($name, $detail) : CheckResult::warning($name, $detail);
    }

    /** Streaming works without it, so it only ever warns. */
    private function setpriv(): CheckResult
    {
        if ($this->setprivPath === '') {
            return CheckResult::warning('setpriv', Text::of('Admin.doctor.binaries.setprivOff'));
        }

        // The same probe the stream supervisor makes.
        $result = $this->execute([$this->setprivPath, '--pdeathsig', 'KILL', '--', 'true']);

        return $result?->succeeded() === true
            ? CheckResult::ok('setpriv', Text::of('Admin.doctor.available'))
            : CheckResult::warning('setpriv', Text::of('Admin.doctor.binaries.setprivUnusable', [$this->setprivPath]));
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command): ?ProcessResult
    {
        try {
            return $this->processes->run($command, timeoutSeconds: self::TIMEOUT_SECONDS, maxOutputBytes: self::MAX_OUTPUT);
        } catch (ProcessException) {
            return null;
        }
    }
}
