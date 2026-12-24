<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;

/**
 * CLI only. Minimal on purpose: the library module will own full probing.
 */
final class FfprobeInspector implements StreamInspector
{
    private const TIMEOUT_SECONDS = 20;

    public function __construct(private readonly string $ffprobePath)
    {
    }

    public function inspect(string $path): MediaInfo
    {
        $data = $this->probe($path, ['-show_entries', 'stream=index,codec_type,codec_name,channels:stream_disposition=attached_pic']);

        $video = null;
        $audio = [];
        $aac   = [];

        foreach ($data['streams'] ?? [] as $stream) {
            $type = $stream['codec_type'] ?? '';

            if ($type === 'video' && $video === null && ($stream['disposition']['attached_pic'] ?? 0) === 0) {
                $video = (string) ($stream['codec_name'] ?? '');
            } elseif ($type === 'audio') {
                $audio[(int) $stream['index']] = (int) ($stream['channels'] ?? 2);

                if (($stream['codec_name'] ?? '') === 'aac') {
                    $aac[] = (int) $stream['index'];
                }
            }
        }

        return new MediaInfo($video, $audio, $aac);
    }

    public function keyframeAtOrBefore(string $path, int $positionMs): int
    {
        if ($positionMs <= 0) {
            return 0;
        }

        $start  = (float) ($this->probe($path, ['-show_entries', 'format=start_time'])['format']['start_time'] ?? 0);
        $target = sprintf('%.3f', $start + $positionMs / 1000);

        // Seeking lands on the preceding keyframe; one packet is enough.
        $data = $this->probe($path, [
            '-select_streams', 'v:0',
            '-read_intervals', $target . '%+#1',
            '-show_entries', 'packet=pts_time',
        ]);

        $pts = $data['packets'][0]['pts_time'] ?? null;

        if (! is_numeric($pts)) {
            throw new RuntimeException('No keyframe found near the requested position.');
        }

        return max(0, (int) round(((float) $pts - $start) * 1000));
    }

    public function subtitleStartMs(string $path, string $demuxer): int
    {
        // The demuxer is named, so the content cannot choose how it is read.
        $start = $this->probe($path, ['-f', $demuxer, '-show_entries', 'format=start_time'])['format']['start_time'] ?? null;

        return is_numeric($start) ? (int) round((float) $start * 1000) : 0;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, mixed>
     */
    private function probe(string $path, array $arguments): array
    {
        $command = ['timeout', (string) self::TIMEOUT_SECONDS, $this->ffprobePath,
            '-v', 'error', '-protocol_whitelist', 'file', '-of', 'json', ...$arguments, 'file:' . $path, ];

        $handle = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);

        if ($handle === false) {
            throw new RuntimeException('Could not start FFprobe.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($handle);
        $data   = json_decode((string) $output, true);

        if ($status !== 0 || ! is_array($data)) {
            throw new RuntimeException('FFprobe could not read the file.');
        }

        return $data;
    }
}
