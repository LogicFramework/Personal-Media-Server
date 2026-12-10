<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Health\Checks\ProcessesCheck;
use Modules\Admin\Health\Status;
use Modules\Jobs\Config\Jobs;

/**
 * What the server is doing right now, for an administrator who wants to know
 * whether it works, what is waiting and whether anything is stuck. Read only.
 */
class Activity
{
    /** Seconds without a sign of life after which a running job is called quiet. */
    private const QUIET_AFTER = 90;

    private const RECENT = 8;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProcessesCheck $processes,
        private readonly Jobs $jobs,
    ) {
    }

    /**
     * Only the state and one line about it, for the indicator that every page
     * of an administrator asks for again and again: no library is counted.
     *
     * @return array{state: string, summary: string}
     */
    public function glance(): array
    {
        $current = $this->current($this->libraryNames());

        return ['state' => $current['state'], 'summary' => $current['summary']];
    }

    /**
     * @return array{
     *     state: string,
     *     summary: string,
     *     processes: list<array{name: string, detail: string, status: string}>,
     *     running: list<array{id: int, label: string, progress: int, runningFor: string, lastSign: string, doing: string, quiet: bool, stalled: bool}>,
     *     waiting: int,
     *     waitingBy: list<array{label: string, count: int}>,
     *     recent: list<array{id: int, label: string, status: string, ago: string, took: string, error: string}>,
     *     libraries: list<array{id: int, name: string, files: int, read: int, matched: int, review: int, errors: int, missing: int}>
     * }
     */
    public function snapshot(): array
    {
        $names = $this->libraryNames();

        return $this->current($names) + [
            'recent'    => $this->recent($names),
            'libraries' => $this->libraries(),
        ];
    }

    /** What a job type does, in the reader's language; the type itself when unknown. */
    public function jobName(string $type): string
    {
        $key  = 'Admin.activity.types.' . $type;
        $text = lang($key);

        return $text === $key ? $type : $text;
    }

    /**
     * What a job's payload says, as sentences. Keys without a sentence are left out.
     *
     * @param array<array-key, mixed> $payload
     * @param array<int, string>      $names   from libraryNames()
     *
     * @return list<string>
     */
    public function jobDetails(array $payload, array $names): array
    {
        $details = [];
        $library = $payload['library_id'] ?? null;

        if (is_int($library)) {
            $details[] = isset($names[$library])
                ? lang('Admin.jobs.detail.library', [$names[$library]])
                : lang('Admin.jobs.detail.deletedLibrary', [(string) $library]);
        }

        if (in_array($payload['kind'] ?? null, ['full', 'incremental'], true)) {
            $details[] = lang('Admin.jobs.detail.' . $payload['kind']);
        }

        $empty = $payload['accept_empty'] ?? null;

        if (is_array($empty) && $empty !== []) {
            $details[] = lang('Admin.jobs.detail.acceptEmpty', [(string) count($empty)]);
        }

        foreach (['subtitle_id' => 'subtitle', 'search_id' => 'search', 'download_id' => 'download'] as $key => $text) {
            if (is_int($payload[$key] ?? null)) {
                $details[] = lang('Admin.jobs.detail.' . $text, [(string) $payload[$key]]);
            }
        }

        return $details;
    }

    /**
     * What is running and waiting, and whether the processes are there.
     *
     * @param array<int, string> $names
     *
     * @return array<string, mixed> the parts of snapshot() up to waitingBy
     */
    private function current(array $names): array
    {
        $processes = $this->processStatus();
        $running   = $this->running($names);
        $waitingBy = $this->waiting($names);
        $waiting   = array_sum(array_column($waitingBy, 'count'));

        $broken  = array_filter($processes, static fn (array $p): bool => $p['status'] === Status::Failed->value);
        $stalled = array_filter($running, static fn (array $r): bool => $r['stalled'] || $r['quiet']);
        $state   = $broken !== [] || $stalled !== [] ? 'attention' : ($running !== [] || $waiting > 0 ? 'working' : 'idle');

        return [
            'state'     => $state,
            'summary'   => $this->summary($state, $running, $waiting, $broken, $stalled),
            'processes' => $processes,
            'running'   => $running,
            'waiting'   => $waiting,
            'waitingBy' => $waitingBy,
        ];
    }

    /**
     * @param list<array<string, mixed>>        $running
     * @param array<array-key, array>           $broken
     * @param array<array-key, array<string, mixed>> $stalled
     */
    private function summary(string $state, array $running, int $waiting, array $broken, array $stalled): string
    {
        if ($broken !== []) {
            return lang('Admin.activity.summary.broken', [(string) (reset($broken)['name'] ?? '')]);
        }

        if ($stalled !== []) {
            return lang('Admin.activity.summary.quiet', [(string) (reset($stalled)['label'] ?? '')]);
        }

        if ($state === 'idle') {
            return lang('Admin.activity.summary.idle');
        }

        $first = $running[0] ?? null;
        $head  = $first === null
            ? lang('Admin.activity.summary.waitingOnly')
            : lang('Admin.activity.summary.running', [$first['label'], (string) $first['progress']]);

        return $waiting > 0 ? lang('Admin.activity.summary.more', [$head, (string) $waiting]) : $head;
    }

    /**
     * @return list<array{name: string, detail: string, status: string}>
     */
    private function processStatus(): array
    {
        return array_map(static fn ($result): array => [
            'name'   => $result->name,
            'detail' => $result->detail,
            'status' => $result->status->value,
        ], $this->processes->run());
    }

    /**
     * @param array<int, string> $names
     *
     * @return list<array{id: int, label: string, progress: int, runningFor: string, lastSign: string, doing: string, quiet: bool, stalled: bool}>
     */
    private function running(array $names): array
    {
        $e    = Dialect::of($this->db);
        $rows = $this->db->query(
            "SELECT id, type, payload, progress, note,
                    {$e->epoch('now()')} - {$e->epoch('coalesce(reserved_at, updated_at)')} AS running_for,
                    {$e->epoch('now()')} - {$e->epoch('coalesce(heartbeat_at, reserved_at, updated_at)')} AS quiet_for
             FROM " . $this->db->prefixTable('jobs') . " WHERE status = 'running' ORDER BY id",
        )->getResultArray();

        return array_map(fn (array $row): array => [
            'id'         => (int) $row['id'],
            'label'      => $this->label($row['type'], $row['payload'], $names),
            'progress'   => (int) $row['progress'],
            'runningFor' => $this->duration((int) $row['running_for']),
            'lastSign'   => $this->duration((int) $row['quiet_for']),
            'doing'      => $this->doing((string) $row['note']),
            'quiet'      => (int) $row['quiet_for'] >= self::QUIET_AFTER,
            'stalled'    => (int) $row['quiet_for'] >= $this->jobs->staleAfter,
        ], $rows);
    }

    /**
     * @param array<int, string> $names
     *
     * @return list<array{label: string, count: int}>
     */
    private function waiting(array $names): array
    {
        $rows = $this->db->query(
            'SELECT type, payload, count(*) AS total FROM ' . $this->db->prefixTable('jobs')
            . " WHERE status = 'queued' GROUP BY type, payload ORDER BY total DESC, type LIMIT 50",
        )->getResultArray();

        $by = [];

        foreach ($rows as $row) {
            $label      = $this->label($row['type'], $row['payload'], $names);
            $by[$label] = ($by[$label] ?? 0) + (int) $row['total'];
        }

        arsort($by);
        $out = [];

        foreach ($by as $label => $count) {
            $out[] = ['label' => (string) $label, 'count' => $count];
        }

        return $out;
    }

    /**
     * @param array<int, string> $names
     *
     * @return list<array{id: int, label: string, status: string, ago: string, took: string, error: string}>
     */
    private function recent(array $names): array
    {
        $e    = Dialect::of($this->db);
        $rows = $this->db->query(
            "SELECT id, type, payload, status, error,
                    {$e->epoch('now()')} - {$e->epoch('updated_at')} AS ago,
                    CASE WHEN reserved_at IS NULL THEN NULL
                         ELSE {$e->epoch('updated_at')} - {$e->epoch('reserved_at')} END AS took
             FROM " . $this->db->prefixTable('jobs')
            . " WHERE status IN ('done', 'failed', 'cancelled') ORDER BY updated_at DESC, id DESC LIMIT " . self::RECENT,
        )->getResultArray();

        return array_map(fn (array $row): array => [
            'id'     => (int) $row['id'],
            'label'  => $this->label($row['type'], $row['payload'], $names),
            'status' => $row['status'],
            'ago'    => $this->duration((int) $row['ago']),
            'took'   => $row['took'] === null ? '' : $this->duration(max(0, (int) $row['took'])),
            'error'  => mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', (string) $row['error'])), 0, 200, '…', 'UTF-8'),
        ], $rows);
    }

    /**
     * What each library holds and how far it has come: files known, read by
     * FFprobe and recognized, waiting for a person, unreadable or gone.
     *
     * @return list<array{id: int, name: string, files: int, read: int, matched: int, review: int, errors: int, missing: int}>
     */
    private function libraries(): array
    {
        $rows = $this->db->query(
            'SELECT l.id, l.name, count(f.id) AS files, count(f.probed_at) AS read,
                    count(*) FILTER (WHERE f.match_status = \'matched\') AS matched,
                    count(*) FILTER (WHERE f.match_status = \'review\') AS review,
                    count(*) FILTER (WHERE f.status = \'error\') AS errors,
                    count(*) FILTER (WHERE f.missing_since IS NOT NULL) AS missing
             FROM ' . $this->db->prefixTable('libraries') . ' l
             LEFT JOIN ' . $this->db->prefixTable('library_folders') . ' lf ON lf.library_id = l.id
             LEFT JOIN ' . $this->db->prefixTable('media_files') . ' f ON f.library_folder_id = lf.id
             GROUP BY l.id, l.name ORDER BY l.name',
        )->getResultArray();

        return array_map(static fn (array $row): array => [
            'id'      => (int) $row['id'],
            'name'    => (string) $row['name'],
            'files'   => (int) $row['files'],
            'read'    => (int) $row['read'],
            'matched' => (int) $row['matched'],
            'review'  => (int) $row['review'],
            'errors'  => (int) $row['errors'],
            'missing' => (int) $row['missing'],
        ], $rows);
    }

    /**
     * @return array<int, string>
     */
    public function libraryNames(): array
    {
        $names = [];

        foreach ($this->db->query('SELECT id, name FROM ' . $this->db->prefixTable('libraries'))->getResultArray() as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * "Scanning a library" and the library it concerns, in the reader's language.
     *
     * @param array<int, string> $names
     */
    private function label(string $type, string $payload, array $names): string
    {
        $text = $this->jobName($type);
        $data = json_decode($payload, true);
        $id   = is_array($data) && is_int($data['library_id'] ?? null) ? $data['library_id'] : null;

        return $id !== null && isset($names[$id]) ? $text . ' · ' . $names[$id] : $text;
    }

    /**
     * "reading|340|1017" as a sentence; a note this version does not know says nothing.
     */
    private function doing(string $note): string
    {
        $parts = explode('|', $note);
        $key   = 'Admin.activity.notes.' . array_shift($parts);
        $text  = lang($key, array_slice($parts, 0, 2));

        return $note === '' || $text === $key ? '' : $text;
    }

    private function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60   => lang('Admin.activity.seconds', [(string) max(0, $seconds)]),
            $seconds < 3600 => lang('Admin.activity.minutes', [(string) intdiv($seconds, 60)]),
            default         => lang('Admin.activity.hours', [(string) intdiv($seconds, 3600), (string) intdiv($seconds % 3600, 60)]),
        };
    }
}
