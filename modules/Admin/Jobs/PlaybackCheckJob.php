<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Admin\Config\Services;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Playback\Config\Services as PlaybackServices;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Config\Pms;
use RuntimeException;

/**
 * Prepares the start of one file like a stream would and records what happened. It runs FFmpeg,
 * which PHP-FPM must not do, and writes nothing below a media root.
 */
final class PlaybackCheckJob implements JobHandler
{
    public const TYPE = 'playback_check';

    public function handle(array $payload, JobContext $context): void
    {
        $fileId = (int) ($payload['file'] ?? 0);
        $row    = $fileId > 0 ? service('mediaDetails')->file($fileId) : null;
        $file   = $row === null ? null : (new MediaPathResolver(config(Pms::class)->mediaRoots))->resolve(
            (string) $row['root_key'],
            ltrim($row['folder_path'] . '/' . $row['relative_path'], '/'),
        );

        if ($file === null) {
            throw new RuntimeException('The file is not available.');
        }

        $context->heartbeat();
        $report = PlaybackServices::remuxProbe()->run($file);
        $context->heartbeat();

        Services::playbackChecks()->record($fileId, $report, time());
    }
}
