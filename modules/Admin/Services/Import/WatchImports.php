<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Admin\Jobs\WatchImportJob;
use Modules\Admin\Services\NotificationTargets;
use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\JobQueue;
use Throwable;

/**
 * Imports of watch history from Jellyfin, Emby or Plex (ADM-10), as an administrator runs them:
 * connect (the worker lists the source's users), map each to an account or skip it, preview (a
 * dry run with counts), import. Every step that reaches the other server is a job; this class
 * only keeps the runs.
 *
 * The address and key are sealed with the installation key in the run's row, never in a job's
 * payload, a note, an error or the audit log, and never shown again. They are removed when the
 * import ends, a step fails, the run is cancelled, or an hour after the last step.
 */
final class WatchImports
{
    public const SOURCES = ['jellyfin', 'emby', 'plex'];

    /** A run holds the key this long after its last step. */
    public const KEEP_SECRET_MINUTES = 60;

    /** Runs older than this are deleted when a new one starts. */
    private const KEEP_RUNS_DAYS = 90;

    /** The list of what was not found keeps at most this many titles. */
    public const MAX_UNMATCHED = 500;

    private const MAX_KEY = 200;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly JobQueue $queue,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Seals the address and key and asks the worker for the source's users.
     *
     * @return array{id: int|null, errors: list<string>}
     */
    public function start(int $actorId, string $source, string $url, #[\SensitiveParameter] string $key, ?string $address = null): array
    {
        $url    = rtrim(trim($url), '/');
        $key    = trim($key);
        $errors = [];

        if (! in_array($source, self::SOURCES, true)) {
            $errors[] = lang('Admin.import.errSource');
        }

        if (NotificationTargets::validUrl($url) === null || parse_url($url, PHP_URL_QUERY) !== null) {
            $errors[] = lang('Admin.import.errUrl');
        }

        if ($key === '' || strlen($key) > self::MAX_KEY || preg_match('/[\x00-\x20\x7F"]/', $key) === 1) {
            $errors[] = lang('Admin.import.errKey');
        }

        if ($errors !== []) {
            return ['id' => null, 'errors' => $errors];
        }

        try {
            $sealed = base64_encode((string) service('encrypter')->encrypt(json_encode(['url' => $url, 'key' => $key], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        } catch (Throwable $e) {
            log_message('error', 'An import key could not be sealed: ' . $e::class);

            return ['id' => null, 'errors' => [lang('Admin.import.errSeal')]];
        }

        $this->db->table('watch_imports')->where('created_at <', Time::now('UTC')->subDays(self::KEEP_RUNS_DAYS)->format('Y-m-d H:i:s'))->delete();

        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        $this->db->table('watch_imports')->insert([
            'source'     => $source,
            'host'       => mb_substr($host . ($port === null ? '' : ':' . $port), 0, 300),
            'secret'     => $sealed,
            'status'     => 'connecting',
            'created_by' => $actorId,
            'created_at' => self::now(),
            'updated_at' => self::now(),
            'expires_at' => self::expiry(),
        ]);
        $id = (int) $this->db->insertID();

        $this->audit->record('import.connect', $actorId, address: $address, context: ['run' => $id, 'source' => $source, 'host' => $host]);
        $this->queue->push(WatchImportJob::TYPE, ['run' => $id, 'step' => WatchImportJob::USERS], queue: 'interactive', maxAttempts: 1);

        return ['id' => $id, 'errors' => []];
    }

    /**
     * The run for the pages: nothing secret.
     *
     * @return array{id: int, source: string, host: string, status: string, users: list<array{id: string, name: string}>,
     *               mapping: array<string, int>, preview: array<string, mixed>|null, result: array<string, mixed>|null,
     *               error: string|null, created_at: string, updated_at: string, has_key: bool}|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->table('watch_imports')->where('id', $id)->get()->getRowArray();

        return $row === null ? null : self::present($row);
    }

    /** @return list<array<string, mixed>> the latest runs, newest first, as find() gives them */
    public function recent(int $limit = 10): array
    {
        return array_map(
            self::present(...),
            $this->db->table('watch_imports')->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray(),
        );
    }

    /**
     * Keeps which account each source user's history goes to (0: skip) and asks the worker for
     * a preview.
     *
     * @param array<array-key, mixed> $mapping source user id => account id
     * @param list<int>               $accounts the ids of existing accounts
     *
     * @return list<string> why it was refused; empty when the preview is queued
     */
    public function preview(int $id, array $mapping, array $accounts): array
    {
        $run = $this->find($id);

        if ($run === null || ! in_array($run['status'], ['connected', 'previewed'], true) || ! $run['has_key']) {
            return [lang('Admin.import.errState')];
        }

        $kept = [];

        foreach ($run['users'] as $user) {
            $account = (int) ($mapping[$user['id']] ?? 0);

            if ($account > 0 && in_array($account, $accounts, true)) {
                $kept[$user['id']] = $account;
            }
        }

        if ($kept === []) {
            return [lang('Admin.import.errNoMapping')];
        }

        $this->update($id, ['mapping' => json_encode($kept, JSON_THROW_ON_ERROR), 'status' => 'previewing', 'preview' => null, 'expires_at' => self::expiry()]);
        $this->queue->push(WatchImportJob::TYPE, ['run' => $id, 'step' => WatchImportJob::PREVIEW], maxAttempts: 1);

        return [];
    }

    /** Starts the import of a previewed run; audited with the preview's counts. */
    public function import(int $actorId, int $id, ?string $address = null): bool
    {
        $run = $this->find($id);

        if ($run === null || $run['status'] !== 'previewed' || ! $run['has_key']) {
            return false;
        }

        $this->update($id, ['status' => 'importing', 'expires_at' => self::expiry()]);
        $this->audit->record('import.started', $actorId, address: $address, context: ['run' => $id, 'source' => $run['source']] + self::totals($run['preview'] ?? []));
        $this->queue->push(WatchImportJob::TYPE, ['run' => $id, 'step' => WatchImportJob::APPLY], maxAttempts: 1);

        return true;
    }

    /** Ends a run that is not importing and forgets its key. */
    public function cancel(int $actorId, int $id, ?string $address = null): bool
    {
        $this->db->table('watch_imports')->where('id', $id)->whereIn('status', ['connecting', 'connected', 'previewing', 'previewed'])
            ->update(['status' => 'cancelled', 'secret' => null, 'updated_at' => self::now()]);

        if ($this->db->affectedRows() === 0) {
            return false;
        }

        $this->audit->record('import.cancelled', $actorId, address: $address, context: ['run' => $id]);

        return true;
    }

    /**
     * Forgets the keys of runs whose time is up; a run still waiting fails with "expired".
     *
     * @return int how many keys were forgotten
     */
    public function expire(): int
    {
        $now = self::now();
        $this->db->table('watch_imports')->where('expires_at <', $now)->whereIn('status', ['connecting', 'connected', 'previewing', 'previewed', 'importing'])
            ->update(['status' => 'failed', 'error' => 'expired', 'secret' => null, 'updated_at' => $now]);
        $failed = $this->db->affectedRows();
        $this->db->table('watch_imports')->where('expires_at <', $now)->where('secret IS NOT NULL')->update(['secret' => null]);

        return $failed + $this->db->affectedRows();
    }

    /**
     * For the worker only: the server to read, with its key opened; null when the run is gone, has
     * no key any more or the key cannot be opened (another installation key).
     */
    public function source(int $id, SourceHttp $http): ?WatchSource
    {
        $row = $this->db->table('watch_imports')->select('source, secret')->where('id', $id)->get()->getRowArray();

        if ($row === null || $row['secret'] === null) {
            return null;
        }

        try {
            $secret = json_decode((string) service('encrypter')->decrypt((string) base64_decode((string) $row['secret'], true)), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            log_message('warning', 'An import key cannot be read: ' . $e::class);

            return null;
        }

        $url = (string) ($secret['url'] ?? '');
        $key = (string) ($secret['key'] ?? '');

        return match ((string) $row['source']) {
            'plex'  => new PlexSource($http, $url, $key),
            'emby'  => new JellyfinSource($http, $url, $key, emby: true),
            default => new JellyfinSource($http, $url, $key),
        };
    }

    /** @param list<array{id: string, name: string}> $users */
    public function connected(int $id, array $users): void
    {
        $this->update($id, ['status' => 'connected', 'users' => json_encode($users, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], 'connecting');
    }

    /** @param array<string, mixed> $preview */
    public function previewed(int $id, array $preview): void
    {
        $this->update($id, ['status' => 'previewed', 'preview' => json_encode($preview, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], 'previewing');
    }

    /** The import ended: the result is kept, the key is not. */
    public function finished(int $id, array $result, ?int $actorId): void
    {
        $this->update($id, ['status' => 'done', 'secret' => null, 'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], 'importing');
        $this->audit->record('import.finished', $actorId, context: ['run' => $id] + self::totals($result));
    }

    /** @param string $error short and without addresses or keys */
    public function failed(int $id, string $error): void
    {
        $this->db->table('watch_imports')->where('id', $id)->whereIn('status', ['connecting', 'previewing', 'importing'])
            ->update(['status' => 'failed', 'error' => mb_substr($error, 0, 100), 'secret' => null, 'updated_at' => self::now()]);
    }

    /** @return array{status: string, mapping: array<string, int>, created_by: int|null}|null */
    public function state(int $id): ?array
    {
        $run = $this->db->table('watch_imports')->select('status, mapping, created_by')->where('id', $id)->get()->getRowArray();

        if ($run === null) {
            return null;
        }

        $mapping = json_decode((string) ($run['mapping'] ?? '{}'), true);

        return [
            'status'     => (string) $run['status'],
            'mapping'    => is_array($mapping) ? array_map(intval(...), $mapping) : [],
            'created_by' => $run['created_by'] === null ? null : (int) $run['created_by'],
        ];
    }

    /**
     * What is audited and shown as the sum: counts only.
     *
     * @param array<string, mixed> $report
     *
     * @return array<string, int>
     */
    public static function totals(array $report): array
    {
        $totals = ['movies' => 0, 'episodes' => 0, 'resumed' => 0, 'kept' => 0, 'unmatched' => 0];

        foreach (is_array($report['users'] ?? null) ? $report['users'] : [] as $user) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) ($user[$key] ?? 0);
            }
        }

        return $totals;
    }

    /** @param array<string, mixed> $values */
    private function update(int $id, array $values, ?string $from = null): void
    {
        $query = $this->db->table('watch_imports')->where('id', $id);

        if ($from !== null) {
            $query->where('status', $from);
        }

        $query->update($values + ['updated_at' => self::now()]);
    }

    /** @param array<string, mixed> $row */
    private static function present(array $row): array
    {
        $decode = static function (mixed $json): ?array {
            $value = $json === null ? null : json_decode((string) $json, true);

            return is_array($value) ? $value : null;
        };

        return [
            'id'         => (int) $row['id'],
            'source'     => (string) $row['source'],
            'host'       => (string) $row['host'],
            'status'     => (string) $row['status'],
            'users'      => array_values(array_filter($decode($row['users']) ?? [], 'is_array')),
            'mapping'    => array_map(intval(...), $decode($row['mapping']) ?? []),
            'preview'    => $decode($row['preview']),
            'result'     => $decode($row['result']),
            'error'      => $row['error'] === null ? null : (string) $row['error'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'has_key'    => $row['secret'] !== null,
        ];
    }

    private static function now(): string
    {
        return Time::now('UTC')->format('Y-m-d H:i:s');
    }

    private static function expiry(): string
    {
        return Time::now('UTC')->addMinutes(self::KEEP_SECRET_MINUTES)->format('Y-m-d H:i:s');
    }
}
