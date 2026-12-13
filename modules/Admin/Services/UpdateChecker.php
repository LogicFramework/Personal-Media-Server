<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Closure;
use Throwable;

/**
 * Asks GitHub once a day whether the running revision is the latest on `main`, and remembers the
 * answer. Only a public address is called, with no account data; the administrator can switch the
 * daily check off. Nothing here installs anything (that is the host's update script).
 */
final class UpdateChecker
{
    public const DEFAULT_REPO = 'LogicFramework/Personal-Media-Server';

    private const API = 'https://api.github.com/repos/';

    /**
     * @param Closure(string): ?array{status: int, json: ?array<string, mixed>}|null $get Fetches a URL; null when it cannot be reached.
     */
    public function __construct(private readonly ?Closure $get = null)
    {
    }

    /** The 40-character revision this server was built from, or null for a build that does not know it. */
    public static function runningRevision(): ?string
    {
        $value = strtolower(trim((string) getenv('PMS_COMMIT')));

        return preg_match('/\A[0-9a-f]{40}\z/', $value) === 1 ? $value : null;
    }

    public function repo(): string
    {
        $repo = (string) getenv('PMS_UPDATE_REPO');

        return preg_match('~\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z~', $repo) === 1 ? $repo : self::DEFAULT_REPO;
    }

    public function isEnabled(): bool
    {
        return service('settings')->get('Update.checkEnabled') !== false;
    }

    public function setEnabled(bool $on): void
    {
        service('settings')->set('Update.checkEnabled', $on);
    }

    /**
     * @return array{state: string, latest?: string, subject?: string, date?: string, behind?: ?int, checkedAt: int}|null
     *         state: current, available or unknown (the running revision is not known)
     */
    public function last(): ?array
    {
        $raw  = (string) service('settings')->get('Update.result');
        $data = $raw === '' ? null : json_decode($raw, true);

        return is_array($data) && isset($data['state'], $data['checkedAt']) ? $data : null;
    }

    public function lastFailure(): ?string
    {
        $failure = (string) service('settings')->get('Update.failure');

        return $failure === '' ? null : $failure;
    }

    public function isAvailable(): bool
    {
        return ($this->last()['state'] ?? '') === 'available';
    }

    /**
     * Asks GitHub and stores the answer. A failed check keeps the previous answer and records why.
     *
     * @return array<string, mixed>|null the new answer, or null when GitHub could not be asked
     */
    public function check(): ?array
    {
        $repo   = $this->repo();
        $latest = $this->fetch(self::API . $repo . '/commits/main');

        if ($latest === null || ! isset($latest['sha']) || ! is_string($latest['sha']) || preg_match('/\A[0-9a-f]{40}\z/', $latest['sha']) !== 1) {
            service('settings')->set('Update.failure', 'unreachable');

            return null;
        }

        $running = self::runningRevision();
        $result  = [
            'latest'    => $latest['sha'],
            'subject'   => mb_substr(strtok((string) ($latest['commit']['message'] ?? ''), "\n") ?: '', 0, 200),
            'date'      => (string) ($latest['commit']['committer']['date'] ?? ''),
            'checkedAt' => time(),
        ];

        if ($running === null) {
            $result += ['state' => 'unknown', 'behind' => null];
        } elseif ($running === $latest['sha']) {
            $result += ['state' => 'current', 'behind' => 0];
        } else {
            // "behind" means the running build is ahead of main (a build of a newer branch): nothing to install.
            $compare = $this->fetch(self::API . $repo . '/compare/' . $running . '...' . $latest['sha']);
            $status  = (string) ($compare['status'] ?? '');
            $result += $status === 'behind' || $status === 'identical'
                ? ['state' => 'current', 'behind' => 0]
                : ['state' => 'available', 'behind' => isset($compare['ahead_by']) ? (int) $compare['ahead_by'] : null];
        }

        service('settings')->set('Update.result', json_encode($result, JSON_UNESCAPED_SLASHES));
        service('settings')->forget('Update.failure');

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function fetch(string $url): ?array
    {
        try {
            $answer = $this->get !== null ? ($this->get)($url) : self::send($url);
        } catch (Throwable) {
            return null;
        }

        // An unknown revision (compare answers 404) is an answer, not an outage.
        if ($answer === null || ($answer['status'] ?? 0) >= 500 || ($answer['status'] ?? 0) === 403 || ($answer['status'] ?? 0) === 429) {
            return null;
        }

        return $answer['json'] ?? [];
    }

    /** @return array{status: int, json: ?array<string, mixed>}|null */
    private static function send(string $url): ?array
    {
        try {
            $response = service('curlrequest', ['timeout' => 8, 'connect_timeout' => 4, 'http_errors' => false])->get($url, [
                'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'PersonalMediaServer-update-check'],
            ]);
            $json     = json_decode((string) $response->getBody(), true);

            return ['status' => $response->getStatusCode(), 'json' => is_array($json) ? $json : null];
        } catch (Throwable $e) {
            log_message('warning', 'The update check could not reach GitHub: ' . $e::class);

            return null;
        }
    }
}
