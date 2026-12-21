<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Closure;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Hls\VideoEncoder;

/**
 * Whether video can be converted, when that is switched on: a moment of a
 * generated picture is encoded with the arguments a stream would use.
 */
final class TranscodeCheck implements HealthCheck
{
    private const TIMEOUT_SECONDS = 30.0;
    private const MAX_OUTPUT      = 65536;

    /** @param Closure(): TranscodeSettings $settings */
    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly FfmpegCommand $ffmpeg,
        private readonly Closure $settings,
    ) {
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.transcode.label');
    }

    public function run(): array
    {
        $settings = ($this->settings)();

        if (! $settings->enabled) {
            return [CheckResult::skipped($this->label(), Text::of('Admin.doctor.transcode.off'))];
        }

        // Software is checked always: it is what a failing graphics card falls back to.
        $results = [
            $this->encodes(VideoEncoder::Software)
                ? CheckResult::ok('libx264', Text::of('Admin.doctor.available'))
                : CheckResult::failed('libx264', Text::of('Admin.doctor.transcode.broken')),
        ];

        if ($settings->encoder !== VideoEncoder::Software) {
            $name      = 'h264_' . $settings->encoder->value;
            $results[] = $this->encodes($settings->encoder)
                ? CheckResult::ok($name, Text::of('Admin.doctor.available'))
                : CheckResult::warning($name, Text::of('Admin.doctor.transcode.fallback'));
        }

        return $results;
    }

    private function encodes(VideoEncoder $encoder): bool
    {
        try {
            return $this->processes->run(
                $this->ffmpeg->encoderTest($encoder),
                timeoutSeconds: self::TIMEOUT_SECONDS,
                maxOutputBytes: self::MAX_OUTPUT,
            )->succeeded();
        } catch (ProcessException) {
            return false;
        }
    }
}
