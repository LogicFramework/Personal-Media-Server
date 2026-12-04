<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Playback\Services\MediaPathResolver;
use Throwable;

/**
 * Owns every FFmpeg streaming process: starts, limits, stops and cleans up.
 * PHP-FPM only writes rows; this class, run from the CLI, acts on them.
 * Exactly one supervisor may run.
 */
final class StreamSupervisor
{
    private const TABLE = 'playback_sessions';

    /** @var array<string, array{process: ManagedProcess, generation: int}> */
    private array $running = [];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly MediaPathResolver $paths,
        private readonly StreamInspector $inspector,
        private readonly ProcessRunner $runner,
        private readonly FfmpegCommand $ffmpeg,
        private readonly HlsCache $cache,
        private readonly int $maxStreams,
        private readonly int $streamIdleSeconds,
        private readonly int $completedCacheSeconds,
        private readonly int $grantIdleSeconds,
        private readonly int $cacheLimitBytes,
    ) {
    }

    /** Call once before the first tick: cleans up after an earlier supervisor. */
    public function boot(): void
    {
        $rows = $this->db->table(self::TABLE)->where('status', 'active')->where('process_id IS NOT NULL')->get()->getResult();

        foreach ($rows as $row) {
            $this->killOrphan((int) $row->process_id);
        }

        $this->cache->clear();
        // A later request restarts whatever is still wanted.
        $this->db->table(self::TABLE)->whereIn('status', ['active', 'complete'])->update(['status' => 'idle', 'process_id' => null]);
    }

    public function tick(): void
    {
        $rows = [];

        foreach ($this->db->table(self::TABLE)->where('mode !=', 'direct')->orderBy('created_at')->get()->getResult() as $row) {
            $rows[$row->id] = $row;
        }

        foreach (array_keys(array_diff_key($this->running, $rows)) as $id) {
            $this->halt($id);
            $this->cache->delete($id);
        }

        $pending = [];

        foreach ($rows as $row) {
            if ($this->review($row)) {
                $pending[] = $row;
            }
        }

        foreach ($pending as $row) {
            if (count($this->running) >= $this->maxStreams || $this->cache->bytes() >= $this->cacheLimitBytes) {
                break;
            }

            $this->start($row);
        }
    }

    public function shutdown(): void
    {
        foreach (array_keys($this->running) as $id) {
            $this->halt($id);
            $this->cache->delete($id);
            $this->db->table(self::TABLE)->where('id', $id)->where('status', 'active')
                ->update(['status' => 'idle', 'process_id' => null]);
        }
    }

    public function runningCount(): int
    {
        return count($this->running);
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

            $offset    = $this->inspector->keyframeAtOrBefore($file->absolutePath, (int) $row->start_offset_ms);
            $directory = $this->cache->prepare($row->id, (int) $row->generation);
            $command   = $this->ffmpeg->hls($file->absolutePath, $directory, $row->mode, $info, $audio, $offset);
            $process   = $this->runner->start($command, $directory . '/ffmpeg.log');

            $this->running[$row->id] = ['process' => $process, 'generation' => (int) $row->generation];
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

    private function fail(object $row, string $message): void
    {
        $this->cache->delete($row->id);
        $this->save($row, ['status' => 'failed', 'process_id' => null, 'error' => mb_scrub($message)]);
        log_message('error', 'Stream {id} failed: {message}', ['id' => $row->id, 'message' => $message]);
    }

    private function halt(string $id): void
    {
        if (isset($this->running[$id])) {
            $this->running[$id]['process']->stop();
            unset($this->running[$id]);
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

    private function killOrphan(int $pid): void
    {
        // Process ids are reused; only kill something that is writing into our cache.
        $commandLine = @file_get_contents("/proc/{$pid}/cmdline");

        if (is_string($commandLine) && str_contains($commandLine, $this->cache->basePath() . '/') && function_exists('posix_kill')) {
            posix_kill($pid, 9);
        }
    }
}
