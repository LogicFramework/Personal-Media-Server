<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Playback\Services\MediaPathResolver;
use Modules\Playback\Services\PlaybackLimits;
use Throwable;

/**
 * Owns every FFmpeg streaming process: starts, limits, stops and cleans up.
 * PHP-FPM only writes rows; this class, run from the CLI, acts on them.
 * Exactly one supervisor may run (SupervisorLock).
 */
final class StreamSupervisor
{
    private const TABLE = 'playback_sessions';

    /** @var array<string, array{process: ManagedProcess, generation: int, bytes: int, progressAt: int}> */
    private array $running = [];

    /** @var list<ManagedProcess> processes that would not die; they keep their slot */
    private array $dying = [];

    private bool $stopRequested = false;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly MediaPathResolver $paths,
        private readonly StreamInspector $inspector,
        private readonly ProcessRunner $runner,
        private readonly FfmpegCommand $ffmpeg,
        private readonly HlsCache $cache,
        private int $maxStreams,
        private int $streamIdleSeconds,
        private int $completedCacheSeconds,
        private int $grantIdleSeconds,
        private int $cacheLimitBytes,
        private int $cacheHardLimitBytes,
        private readonly int $stallSeconds,
        private readonly OrphanReaper $orphans,
    ) {
    }

    /** Takes over limits changed while running; the next tick acts on them. */
    public function applyLimits(PlaybackLimits $limits): void
    {
        $this->maxStreams            = $limits->maxStreams;
        $this->streamIdleSeconds     = $limits->streamIdleSeconds;
        $this->completedCacheSeconds = $limits->completedCacheSeconds;
        $this->grantIdleSeconds      = $limits->grantIdleSeconds;
        $this->cacheLimitBytes       = $limits->cacheLimitBytes;
        $this->cacheHardLimitBytes   = $limits->cacheHardLimitBytes;
    }

    /** Call once before the first tick: cleans up after an earlier supervisor. */
    public function boot(): void
    {
        // Needs no database, so orphans do not live on while it is unavailable.
        $killed = $this->orphans->reap();

        if ($killed > 0) {
            log_message('warning', 'Stopped {count} orphaned stream process(es).', ['count' => $killed]);
        }

        $this->cache->clear();
        // A later request restarts whatever is still wanted.
        $this->db->table(self::TABLE)->whereIn('status', ['active', 'complete'])->update(['status' => 'idle', 'process_id' => null]);
    }

    public function tick(): void
    {
        $this->dying = array_values(array_filter($this->dying, static function (ManagedProcess $process): bool {
            $process->stop();

            return $process->isRunning();
        }));

        $rows = [];

        // A stopped session is over: its grant cannot become valid again.
        foreach ($this->db->table(self::TABLE)->where('mode !=', 'direct')->where('status !=', 'stopped')->orderBy('created_at')->get()->getResult() as $row) {
            $rows[$row->id] = $row;
        }

        foreach (array_keys(array_diff_key($this->running, $rows)) as $id) {
            $this->halt($id);
        }

        foreach ($this->cache->sessionIds() as $id) {
            if (! isset($rows[$id])) {
                $this->cache->delete($id);
            }
        }

        $pending = [];

        foreach ($rows as $row) {
            if ($this->review($row)) {
                $pending[] = $row;
            }
        }

        $this->enforceCacheHardLimit($rows);

        foreach ($pending as $row) {
            if ($this->stopRequested || $this->runningCount() >= $this->maxStreams || ! $this->makeRoom($rows)) {
                break;
            }

            $this->start($row);
        }
    }

    /** Safe to call from a signal handler: no further stream is started. */
    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    /**
     * Stops every process and removes its files. The processes are stopped first,
     * so an unavailable database cannot leave any of them behind.
     */
    public function shutdown(): void
    {
        $ids = array_keys($this->running);

        foreach ($ids as $id) {
            $this->halt($id);
            $this->cache->delete($id);
        }

        if ($ids === []) {
            return;
        }

        try {
            $this->db->table(self::TABLE)->whereIn('id', $ids)->where('status', 'active')
                ->update(['status' => 'idle', 'process_id' => null]);
        } catch (Throwable $e) {
            // The next tick or boot corrects the rows.
            log_message('error', 'Stopped streams could not be recorded: {message}', ['message' => $e->getMessage()]);
        }
    }

    /** Processes that exist, including any that could not be killed yet. */
    public function runningCount(): int
    {
        return count($this->running) + count($this->dying);
    }

    /** Brings one session up to date. Returns true when it is waiting to start. */
    private function review(object $row): bool
    {
        $id  = $row->id;
        $now = Time::now('UTC')->getTimestamp();
        $quiet = $now - strtotime($row->last_seen_at);

        if ($row->revoked_at !== null || $now >= strtotime($row->expires_at) || $quiet >= $this->grantIdleSeconds) {
            if ($row->status !== 'stopped') {
                $this->halt($id);
                $this->cache->delete($id);
                $this->save($row, ['status' => 'stopped', 'process_id' => null]);
            }

            return false;
        }

        // A seek raised the generation: the current run is obsolete.
        if (isset($this->running[$id]) && $this->running[$id]['generation'] !== (int) $row->generation) {
            $this->halt($id);
            $this->cache->delete($id);
        }

        if (isset($this->running[$id])) {
            $process = $this->running[$id]['process'];

            if (! $process->isRunning()) {
                unset($this->running[$id]);
                $this->finish($row, (int) $process->exitCode());
            } elseif ($quiet >= $this->streamIdleSeconds) {
                $this->halt($id);
                $this->cache->delete($id);
                $this->save($row, ['status' => 'idle', 'process_id' => null]);
            } elseif ($this->isStalled($id, $now)) {
                $this->fail($row, "FFmpeg produced no output for {$this->stallSeconds} s.");
            }

            return false;
        }

        if ($row->status === 'complete' && $quiet >= $this->completedCacheSeconds) {
            $this->cache->delete($id);
            $this->save($row, ['status' => 'idle']);
        } elseif ($row->status === 'active') {
            // Marked running, but this supervisor has no process for it.
            $this->save($row, ['status' => 'idle', 'process_id' => null]);
        } elseif ($row->status === 'created') {
            if ($quiet < $this->streamIdleSeconds) {
                return true;
            }

            $this->cache->delete($id);
            $this->save($row, ['status' => 'idle']);
        }

        return false;
    }

    private function start(object $row): void
    {
        try {
            $file = $this->paths->resolve($row->media_root_key, $row->relative_path);

            if ($file === null) {
                $this->fail($row, 'The media file is not available.');

                return;
            }

            $info  = $this->inspector->inspect($file->absolutePath);
            $audio = $row->audio_stream_index === null ? null : (int) $row->audio_stream_index;

            if ($info->videoCodec === null) {
                $this->fail($row, 'The file has no video stream.');

                return;
            }

            if ($audio !== null && ! isset($info->audioChannels[$audio])) {
                $this->fail($row, 'The requested audio stream does not exist.');

                return;
            }

            $offset = $this->inspector->keyframeAtOrBefore($file->absolutePath, (int) $row->start_offset_ms);

            // Probing can take a while; the viewer may have stopped or seeked.
            if (! $this->isStillWanted($row)) {
                return;
            }

            $directory = $this->cache->prepare($row->id, (int) $row->generation);
            $channels  = $row->audio_channels === null ? null : (int) $row->audio_channels;
            $command   = $this->ffmpeg->hls($file->absolutePath, $directory, $row->mode, $info, $audio, $offset, $channels);
            $process   = $this->runner->start($command, $directory . '/ffmpeg.log');

            $this->running[$row->id] = [
                'process'    => $process,
                'generation' => (int) $row->generation,
                'bytes'      => 0,
                'progressAt' => Time::now('UTC')->getTimestamp(),
            ];
            $this->save($row, ['status' => 'active', 'process_id' => $process->pid(), 'actual_offset_ms' => $offset, 'error' => null]);
        } catch (Throwable $e) {
            $this->fail($row, $e->getMessage());
        }
    }

    private function finish(object $row, int $exitCode): void
    {
        if ($exitCode === 0) {
            $this->save($row, ['status' => 'complete', 'process_id' => null]);

            return;
        }

        $log = $this->cache->directory($row->id, (int) $row->generation) . '/ffmpeg.log';
        $this->fail($row, "FFmpeg exited with {$exitCode}: " . (is_file($log) ? substr((string) file_get_contents($log), -1000) : ''));
    }

    private function isStillWanted(object $row): bool
    {
        return $this->db->table(self::TABLE)
            ->where('id', $row->id)
            ->where('generation', $row->generation)
            ->where('revoked_at', null)
            ->countAllResults() === 1;
    }

    /** True when the stream's files have not changed in size for too long. */
    private function isStalled(string $id, int $now): bool
    {
        $bytes = $this->cache->sessionBytes($id);

        if ($bytes !== $this->running[$id]['bytes']) {
            $this->running[$id]['bytes']      = $bytes;
            $this->running[$id]['progressAt'] = $now;

            return false;
        }

        return $now - $this->running[$id]['progressAt'] >= $this->stallSeconds;
    }

    /**
     * True when a new stream may start. Files of finished streams that nobody is
     * fetching are given up first, longest unused first.
     *
     * @param array<string, object> $rows
     */
    private function makeRoom(array $rows): bool
    {
        $bytes = $this->cache->bytes();

        if ($bytes < $this->cacheLimitBytes) {
            return true;
        }

        $now      = Time::now('UTC')->getTimestamp();
        $finished = [];

        foreach ($this->cache->sessionIds() as $id) {
            $row = $rows[$id] ?? null;

            if ($row !== null && ! isset($this->running[$id]) && $row->status === 'complete'
                && $now - strtotime($row->last_seen_at) >= $this->streamIdleSeconds) {
                $finished[$id] = strtotime($row->last_seen_at);
            }
        }

        asort($finished);

        foreach (array_keys($finished) as $id) {
            $bytes -= $this->cache->sessionBytes($id);
            $this->cache->delete($id);
            $this->save($rows[$id], ['status' => 'idle']);
            $rows[$id]->status = 'idle';

            if ($bytes < $this->cacheLimitBytes) {
                return true;
            }
        }

        return false;
    }

    /**
     * Running streams keep every segment, so they can outgrow the cache. At the
     * hard limit the largest one is stopped, one per tick.
     *
     * @param array<string, object> $rows
     */
    private function enforceCacheHardLimit(array $rows): void
    {
        if ($this->running === [] || $this->cache->bytes() < $this->cacheHardLimitBytes) {
            return;
        }

        // Finished streams go first.
        $this->makeRoom($rows);

        if ($this->cache->bytes() < $this->cacheHardLimitBytes) {
            return;
        }

        $sizes = [];

        foreach (array_keys($this->running) as $id) {
            $sizes[$id] = $this->cache->sessionBytes($id);
        }

        arsort($sizes);
        $this->fail($rows[array_key_first($sizes)], 'The stream cache is full.');
    }

    private function fail(object $row, string $message): void
    {
        // A process may exist already, for example when recording it failed.
        $this->halt($row->id);
        $this->cache->delete($row->id);
        $this->save($row, ['status' => 'failed', 'process_id' => null, 'error' => mb_scrub($message)]);
        log_message('error', 'Stream {id} failed: {message}', ['id' => $row->id, 'message' => $message]);
    }

    private function halt(string $id): void
    {
        if (! isset($this->running[$id])) {
            return;
        }

        $process = $this->running[$id]['process'];
        $process->stop();
        unset($this->running[$id]);

        if ($process->isRunning()) {
            $this->dying[] = $process;
        }
    }

    /**
     * @param array<string, int|string|null> $values
     */
    private function save(object $row, array $values): void
    {
        // The generation guard keeps a concurrent seek from being overwritten.
        $this->db->table(self::TABLE)->where('id', $row->id)->where('generation', $row->generation)->update($values);
    }
}
