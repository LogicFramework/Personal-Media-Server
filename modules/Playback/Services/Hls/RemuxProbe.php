<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use Modules\Playback\Services\Grants\MediaFile;
use Throwable;

/**
 * Prepares the first seconds of a file exactly as a Cast or browser stream would, into a scratch
 * folder of the stream cache, and says whether FFmpeg produced a playable start. Reads the media
 * file, writes nothing below a media root. CLI only: PHP-FPM never runs external processes.
 */
final class RemuxProbe
{
    public function __construct(
        private readonly FfprobeInspector $inspector,
        private readonly FfmpegCommand $ffmpeg,
        private readonly ProcessLauncher $launcher,
        private readonly HlsCache $cache,
        private readonly int $pollMicroseconds = 100_000,
    ) {
    }

    /**
     * @param string $mode remux or audio_transcode (video is never converted by a probe)
     */
    public function run(MediaFile $file, string $mode = 'remux', int $timeoutSeconds = 30): RemuxProbeReport
    {
        $started = hrtime(true);
        $elapsed = static fn (): float => (hrtime(true) - $started) / 1e9;

        try {
            $info = $this->inspector->inspect($file->absolutePath);
        } catch (Throwable $e) {
            return new RemuxProbeReport(false, 'unreadable', null, [], $e->getMessage(), $elapsed());
        }

        if ($info->videoCodec === null) {
            return new RemuxProbeReport(false, 'no_video', null, $info->audioChannels, '', $elapsed());
        }

        $id        = $this->scratchId();
        $directory = $this->cache->prepare($id, 0);
        $process   = null;

        try {
            try {
                $command = $this->ffmpeg->hls($file->absolutePath, $directory, $mode, $info, null, 0);
                $process = $this->launcher->start($command, $directory . '/ffmpeg.log');
            } catch (Throwable $e) {
                return new RemuxProbeReport(false, 'cannot_start', $info->videoCodec, $info->audioChannels, $e->getMessage(), $elapsed());
            }

            do {
                // Asked first: a short file can finish between the two looks.
                $running = $process->isRunning();

                // FFmpeg also writes a first segment as it gives up: while it runs,
                // wait for a second one; a finished run must have succeeded.
                $playable = $running
                    ? is_file($directory . '/seg00001.m4s')
                    : $process->exitCode() === 0;

                if ($playable && $this->hasStart($directory)) {
                    return new RemuxProbeReport(true, 'ok', $info->videoCodec, $info->audioChannels, '', $elapsed());
                }

                if (! $running) {
                    $code = $process->exitCode();

                    return new RemuxProbeReport(false, 'ended', $info->videoCodec, $info->audioChannels, trim('exit code ' . ($code ?? '?') . "\n" . $this->log($directory) . "\n" . implode(' ', array_map('escapeshellarg', $command))), $elapsed());
                }

                usleep($this->pollMicroseconds);
            } while ($elapsed() < $timeoutSeconds);

            return new RemuxProbeReport(false, 'timeout', $info->videoCodec, $info->audioChannels, $this->log($directory), $elapsed());
        } finally {
            $process?->stop();
            $this->cache->delete($id);
        }
    }

    /** A random version 4 UUID, the form the stream cache accepts. */
    private function scratchId(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function hasStart(string $directory): bool
    {
        return is_file($directory . '/index.m3u8') && is_file($directory . '/init.mp4') && (int) @filesize($directory . '/seg00000.m4s') > 0;
    }

    private function log(string $directory): string
    {
        $log = $directory . '/ffmpeg.log';

        return is_file($log) ? trim(substr((string) file_get_contents($log), -1500)) : '';
    }
}
