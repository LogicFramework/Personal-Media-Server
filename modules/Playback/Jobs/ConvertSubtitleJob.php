<?php

declare(strict_types=1);

namespace Modules\Playback\Jobs;

use Config\Pms;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Playback\Config\Subtitles;
use Modules\Playback\Services\Captions\SubtitleConverter;
use Modules\Playback\Services\Captions\SubtitleException;
use Modules\Playback\Services\Grants\MediaFile;
use Modules\Playback\Services\Grants\MediaPathResolver;

/**
 * The "convert_subtitle" job: one subtitle to WebVTT in the cache. Payload: subtitle_id.
 */
final class ConvertSubtitleJob implements JobHandler
{
    public const TYPE = 'convert_subtitle';

    public function handle(array $payload, JobContext $context): void
    {
        $id = $payload['subtitle_id'] ?? null;

        if (! is_int($id)) {
            throw new PermanentJobFailure('Invalid subtitle job payload.');
        }

        $details  = service('mediaDetails');
        $subtitle = $details->subtitle($id);
        $file     = $subtitle === null ? null : $details->file((int) $subtitle['media_file_id']);

        // The entry was removed while the job waited.
        if ($file === null) {
            return;
        }

        $config   = config(Pms::class);
        $paths    = new MediaPathResolver($config->mediaRoots);
        $external = $subtitle['source'] !== 'embedded';

        if ($subtitle['source'] === 'downloaded') {
            // Kept in the application's own storage, named by a hash: no media root is involved.
            $stored = $config->subtitleStore() . '/' . $subtitle['relative_path'];
            $path   = preg_match('#^[0-9a-f]{2}/[0-9a-f]{64}\.(srt|vtt|ass|ssa)$#D', (string) $subtitle['relative_path']) === 1 && is_file($stored) ? $stored : null;
        } else {
            // Both kinds of path are relative to the library folder.
            $name   = $external ? $subtitle['relative_path'] : $file['relative_path'];
            $source = $paths->resolve($file['root_key'], ltrim($file['folder_path'] . '/' . $name, '/'));
            $path   = $source instanceof MediaFile ? $source->absolutePath : null;
        }

        if ($path === null) {
            $details->setSubtitleCache($id, 'failed');

            throw new PermanentJobFailure('The subtitle source is not available.');
        }

        $converter = new SubtitleConverter(
            // Extraction reads the whole video, which can outlast the job's reservation.
            new NativeProcessRunner(whileWaiting: $context->heartbeat(...)),
            $config->cachePath,
            $paths->rootPaths(),
            $config->ffmpegPath,
            $config->ffprobePath,
            config(Subtitles::class)->extractTimeoutSeconds,
        );

        try {
            $result = $external
                ? $converter->convertFile($path, $subtitle['language'])
                : $converter->extractTrack($path, (int) $subtitle['stream_index'], $subtitle['language']);
        } catch (SubtitleException $e) {
            $details->setSubtitleCache($id, 'failed');

            throw new PermanentJobFailure($e->getMessage());
        }

        $details->setSubtitleCache($id, 'ready', substr($result->path, strlen(rtrim($config->cachePath, '/')) + 1));
    }
}
