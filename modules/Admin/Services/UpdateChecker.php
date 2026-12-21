<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Closure;
use Throwable;

/**
 * Asks GitHub once a day whether the running build is the latest, and remembers the answer. A
 * published image knows its release (PMS_RELEASE) and is compared with the newest release; a build
 * from source is compared with the latest revision on `main`. Only a public address is called, with no account data; the administrator can switch the
 * daily check off. Nothing here installs anything (that is the host's update script).
 */
final class UpdateChecker
{
    public const DEFAULT_REPO = 'LogicFramework/Personal-Media-Server';

    private const API = 'https://api.github.com/repos/';

    /**
     * @param Closure(string): ?array{status: int, json: ?array<mixed>}|null $get Fetches a URL; null when it cannot be reached.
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

    /** The release a published image was built for (`0.3.0`), or null for a build from source. */
    public static function runningRelease(): ?string
    {
        $value = ltrim(trim((string) getenv('PMS_RELEASE')), 'v');

        return preg_match('/\A\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?\z/', $value) === 1 ? $value : null;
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
        $repo = $this->repo();

        if (self::runningRelease() !== null) {
            return $this->checkRelease($repo, self::runningRelease());
        }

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

        $this->remember($result);

        return $result;
    }

    /**
     * Compares a published image with the newest release that is not a draft. Releases before 1.0 are
     * pre-releases, so GitHub's "latest release" (which skips them) is not used.
     *
     * @return array<string, mixed>|null
     */
    private function checkRelease(string $repo, string $running): ?array
    {
        $releases = $this->fetch(self::API . $repo . '/releases?per_page=20');
        $newest   = null;

        foreach (is_array($releases) && array_is_list($releases) ? $releases : [] as $release) {
            $tag = is_array($release) && ($release['draft'] ?? false) === false ? ltrim((string) ($release['tag_name'] ?? ''), 'v') : '';

            if (preg_match('/\A\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?\z/', $tag) === 1 && ($newest === null || version_compare($tag, $newest['tag'], '>'))) {
                $newest = ['tag' => $tag, 'date' => (string) ($release['published_at'] ?? '')];
            }
        }

        if ($newest === null) {
            service('settings')->set('Update.failure', 'unreachable');

            return null;
        }

        $result = [
            'latest'    => 'v' . $newest['tag'],
            'subject'   => '',
            'date'      => $newest['date'],
            'checkedAt' => time(),
            'state'     => version_compare($newest['tag'], $running, '>') ? 'available' : 'current',
            'behind'    => null,
        ];

        $this->remember($result);

        return $result;
    }

    /**
     * Stores the answer; a newer version also goes to the administrators' notifications, once.
     *
     * @param array<string, mixed> $result
     */
    private function remember(array $result): void
    {
        service('settings')->set('Update.result', json_encode($result, JSON_UNESCAPED_SLASHES));
        service('settings')->forget('Update.failure');

        if ($result['state'] === 'available') {
            service('notifications')->recordUpdate((string) $result['latest']);
        }
    }

    /** @return array<mixed>|null an object or, for a list endpoint, a list */
    private function fetch(string $url): ?array
    {
        // GitHub's answers may be a minute old (Cache-Control: public, max-age=60, s-maxage=60), so a
        // check right after a push could still name the revision before it. An address it has not
        // seen yet is answered afresh (validate: GitHub does not say so; the extra parameter is ignored).
        $url .= (str_contains($url, '?') ? '&' : '?') . 't=' . time();

        try {
            $answer = $this->get !== null ? ($this->get)($url) : self::send($url);
        } catch (Throwable) {
            return null;
        }

        // An unknown revision (compare answers 404) is an answer, not an outage.
        if ($answer === null || $answer['status'] >= 500 || $answer['status'] === 403 || $answer['status'] === 429) {
            return null;
        }

        return $answer['json'] ?? [];
    }

    /** @return array{status: int, json: ?array<mixed>}|null */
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
