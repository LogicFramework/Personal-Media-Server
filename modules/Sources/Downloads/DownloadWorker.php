<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

use Closure;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Probe\StreamKind;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Repositories\SourceRepository;
use RuntimeException;

/**
 * One download from the request to the import root (EXTERNAL-SOURCES §10): the policy first,
 * then quota, size and free space, then the file is fetched by the guarded fetcher into the
 * staging folder, checked (size, type by content, checksum when one was published, FFprobe
 * must recognise it) and only then given a new name in the import root. A file that fails any
 * step is deleted from staging and nothing reaches the import root.
 */
final class DownloadWorker
{
    public const COMPLETED = 'completed';
    public const FAILED    = 'failed';
    public const REFUSED   = 'refused';
    public const SKIPPED   = 'skipped';

    /** Media types a source may serve a file as; the real type is read from the content afterwards. */
    private const SERVED_AS = ['video/mp4', 'video/x-matroska', 'video/webm', 'video/x-msvideo', 'video/mpeg', 'video/mp2t', 'application/octet-stream', 'binary/octet-stream'];

    /**
     * @param list<string>        $mediaRoots paths of every media root, which staging must stay out of
     * @param Closure(string): int $freeSpace  free bytes where a path lives
     */
    public function __construct(
        private readonly DownloadRepository $tasks,
        private readonly SourceRepository $sources,
        private readonly DownloadPolicy $policy,
        private readonly Fetcher $fetcher,
        private readonly MediaProber $prober,
        private readonly ImportRoot $import,
        private readonly string $staging,
        private readonly array $mediaRoots,
        private readonly int $maxFileBytes,
        private readonly int $quotaBytes,
        private readonly int $minFreeBytes,
        private readonly Closure $freeSpace,
        private readonly MediaSniffer $sniffer = new MediaSniffer(),
    ) {
    }

    public function run(int $taskId): string
    {
        $task = $this->tasks->find($taskId);

        if ($task === null || $task['status'] !== 'queued') {
            return self::SKIPPED;
        }

        $terms   = $this->sources->downloadTerms((int) $task['source_id']);
        $refusal = $this->policy->refusal($terms, (string) $task['url'], $task['requires_approval'] === true || $task['requires_approval'] === 't', $task['approved_by'] === null ? null : (int) $task['approved_by']);

        if ($refusal !== null || $terms === null) {
            $this->tasks->refuse($taskId, $refusal ?? Refusal::NOT_AUTHORIZED);

            return self::REFUSED;
        }

        try {
            $root = $this->import->assertUsable();
            $this->prepareStaging($root);
        } catch (RuntimeException) {
            $this->tasks->refuse($taskId, Refusal::IMPORT_ROOT);

            return self::REFUSED;
        }

        $room = min($this->maxFileBytes, ($this->freeSpace)($this->staging) - $this->minFreeBytes, ($this->freeSpace)($root) - $this->minFreeBytes, $this->quotaBytes - $this->tasks->importedBytes());

        if ($room <= 0) {
            $this->tasks->refuse($taskId, Refusal::NO_ROOM);

            return self::REFUSED;
        }

        if (! $this->tasks->start($taskId)) {
            return self::SKIPPED;
        }

        $staged = $this->staging . '/' . bin2hex(random_bytes(16)) . '.part';

        try {
            $this->fetcher->download((string) $task['url'], new FetchRules($terms['hosts'], contentTypes: self::SERVED_AS, maxBytes: $room, minDelaySeconds: 5, dailyCap: 500), $staged);

            return $this->checkAndImport($taskId, $task, $staged);
        } catch (FetchException $e) {
            return $this->failed($taskId, $e->reason);
        } catch (RuntimeException $e) {
            return $this->failed($taskId, 'import_failed');
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    /**
     * @param array<string, mixed> $task
     */
    private function checkAndImport(int $taskId, array $task, string $staged): string
    {
        $size = is_file($staged) ? (int) filesize($staged) : 0;

        if ($size === 0) {
            return $this->failed($taskId, 'empty');
        }

        $extension = $this->sniffer->extension($staged);

        if ($extension === null) {
            return $this->failed($taskId, 'not_media');
        }

        $sha256 = (string) hash_file('sha256', $staged);

        if ($task['expected_sha256'] !== null && ! hash_equals((string) $task['expected_sha256'], $sha256)) {
            return $this->failed($taskId, 'checksum');
        }

        try {
            $info = $this->prober->probe($staged);
        } catch (ProbeException) {
            return $this->failed($taskId, 'not_media');
        }

        if ($info->streamsOfKind(StreamKind::Video) === []) {
            return $this->failed($taskId, 'not_media');
        }

        $name = ImportNames::of((string) $task['kind'], (string) $task['name'], $task['season_number'] === null ? null : (int) $task['season_number'], $task['episode_number'] === null ? null : (int) $task['episode_number']);
        $path = $this->import->place($staged, $name['folder'], $name['base'], $extension);

        $this->tasks->complete($taskId, $size, $sha256, $path);

        return self::COMPLETED;
    }

    private function failed(int $taskId, string $reason): string
    {
        $this->tasks->fail($taskId, $reason);

        return self::FAILED;
    }

    /**
     * @throws RuntimeException when staging cannot be used
     */
    private function prepareStaging(string $importRoot): void
    {
        if ($this->staging === '' || (! is_dir($this->staging) && ! @mkdir($this->staging, 0775, true) && ! is_dir($this->staging))) {
            throw new RuntimeException('Staging is not usable.');
        }

        $staging = realpath($this->staging);

        if ($staging === false) {
            throw new RuntimeException('Staging is not usable.');
        }

        foreach ([$importRoot, ...array_filter(array_map(static fn (string $p): string|false => realpath($p), $this->mediaRoots))] as $root) {
            if (str_starts_with($staging . '/', $root . '/') || str_starts_with($root . '/', $staging . '/')) {
                throw new RuntimeException('Staging must be outside every media root.');
            }
        }
    }
}
