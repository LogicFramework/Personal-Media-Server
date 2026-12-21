<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

use Modules\Jobs\Services\JobQueue;
use Modules\Library\Services\MediaDetails;
use Modules\Playback\Jobs\ConvertSubtitleJob;
use Modules\Playback\Services\Decision\MediaInfoMapper;

/**
 * The web side of WebVTT delivery. Converting needs FFmpeg, so a missing file is
 * only queued here and produced by a worker.
 */
class SubtitleCache
{
    private const NAME = '#^subtitles/[0-9a-f]{2}/[0-9a-f]{64}\.vtt$#D';

    public function __construct(
        private readonly MediaDetails $details,
        private readonly JobQueue $queue,
        private readonly string $cachePath,
    ) {
    }

    /**
     * Whether a subtitle can be turned into WebVTT.
     *
     * @param array<string, mixed> $subtitle  a subtitles row
     * @param string               $videoPath path or name of its video file
     */
    public function isDeliverable(array $subtitle, string $videoPath): bool
    {
        if (! MediaInfoMapper::flag($subtitle['is_text'])) {
            return false;
        }

        return $subtitle['source'] !== 'embedded'
            ? SubtitleConverter::acceptsFile((string) $subtitle['relative_path'])
            : SubtitleConverter::acceptsStream($videoPath, (string) $subtitle['format']);
    }

    /**
     * X-Accel-Redirect target of the converted subtitle, or null when it is not there.
     *
     * @param array<string, mixed> $subtitle
     */
    public function accelUri(array $subtitle): ?string
    {
        $name = (string) $subtitle['cache_name'];

        // The cache is disposable: a row may outlive its file.
        return $subtitle['cache_status'] === 'ready' && preg_match(self::NAME, $name) === 1
            && is_file(rtrim($this->cachePath, '/') . '/' . $name)
                ? '/_cache/' . $name
                : null;
    }

    /**
     * The converted file itself, or null when it is not there.
     *
     * @param array<string, mixed> $subtitle
     */
    public function path(array $subtitle): ?string
    {
        $uri = $this->accelUri($subtitle);

        return $uri === null ? null : rtrim($this->cachePath, '/') . substr($uri, strlen('/_cache'));
    }

    /**
     * Queues a conversion. A converted file that is still current is found again at once.
     *
     * @param array<string, mixed> $subtitle
     */
    public function request(array $subtitle): void
    {
        $id = (int) $subtitle['id'];

        if ($subtitle['cache_status'] !== 'ready') {
            $this->details->setSubtitleCache($id, 'pending');
        }

        // A viewer is waiting: the queue a worker keeps free of long scans.
        $this->queue->push(ConvertSubtitleJob::TYPE, ['subtitle_id' => $id], queue: 'interactive', dedupeKey: ConvertSubtitleJob::TYPE . ':' . $id);
    }
}
