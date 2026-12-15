<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Admin\Jobs\PlaybackCheckJob;
use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\JobQueue;
use Modules\Playback\Services\Hls\RemuxProbeReport;

/**
 * The trial run of a file's stream preparation as the web interface sees it. PHP-FPM runs no
 * programs: it asks the worker for a run and reads what the worker recorded.
 */
class PlaybackChecks
{
    private const KEY = 'PlaybackCheck.file';

    public function __construct(
        private readonly JobQueue $queue,
        private readonly AuditLog $audit,
    ) {
    }

    /** @return bool false when a run for this file was already waiting or running */
    public function requestBy(int $fileId, int $actorId, ?string $address): bool
    {
        if (! $this->queue->push(PlaybackCheckJob::TYPE, ['file' => $fileId], priority: 10, maxAttempts: 1, dedupeKey: $this->dedupeKey($fileId))->created) {
            return false;
        }

        $this->audit->record('playback_check.requested', $actorId, address: $address);

        return true;
    }

    public function isRequested(int $fileId): bool
    {
        return $this->queue->isActive($this->dedupeKey($fileId));
    }

    /** Keeps only the newest result of each file. */
    public function record(int $fileId, RemuxProbeReport $report, int $now): void
    {
        service('settings')->set(self::KEY . '.' . $fileId, json_encode([
            'at'      => $now,
            'ok'      => $report->ok,
            'reason'  => $report->reason,
            'video'   => $report->videoCodec,
            'audio'   => $report->audioChannels,
            'detail'  => $report->detail,
            'seconds' => round($report->seconds, 1),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{at: int, ok: bool, reason: string, video: ?string, audio: array<int, int>, detail: string, seconds: float}|null */
    public function latest(int $fileId): ?array
    {
        $json = service('settings')->get(self::KEY . '.' . $fileId);
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) && isset($data['at'], $data['ok'], $data['reason']) ? $data : null;
    }

    private function dedupeKey(int $fileId): string
    {
        return 'playback_check:' . $fileId;
    }
}
