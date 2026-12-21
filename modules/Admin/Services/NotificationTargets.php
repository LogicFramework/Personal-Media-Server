<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\AuditLog;
use Throwable;

/**
 * Where news of the server is sent (ADM-09): at most ten ntfy topics or webhooks, each with the
 * events it wants. Addresses, topics, tokens and secrets are sealed with the installation key, as
 * the SMTP password is, and never put back into a page; the page names a target by its host.
 */
final class NotificationTargets
{
    public const MAX = 10;
    public const KINDS = ['ntfy', 'webhook'];

    /** titles: new movies and episodes; requests: a member asked for a title; updates: a newer version. */
    public const EVENTS = ['titles', 'requests', 'updates'];

    private const MAX_URL    = 500;
    private const MAX_SECRET = 200;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * For the page: nothing secret.
     *
     * @return list<array{id: int, kind: string, host: string, events: list<string>, last_status: ?string, last_error: ?string, last_at: ?string}>
     */
    public function all(): array
    {
        $rows = $this->db->table('notification_targets')->orderBy('id')->get()->getResultArray();

        return array_map(static fn (array $r): array => [
            'id'          => (int) $r['id'],
            'kind'        => (string) $r['kind'],
            'host'        => (string) $r['host'],
            'events'      => self::events((string) $r['events']),
            'last_status' => $r['last_status'] === null ? null : (string) $r['last_status'],
            'last_error'  => $r['last_error'] === null ? null : (string) $r['last_error'],
            'last_at'     => $r['last_at'] === null ? null : (string) $r['last_at'],
        ], $rows);
    }

    /** @return list<int> targets that want an event */
    public function subscribedTo(string $event): array
    {
        return array_values(array_map(
            static fn (array $target): int => $target['id'],
            array_filter($this->all(), static fn (array $target): bool => in_array($event, $target['events'], true)),
        ));
    }

    /**
     * For the worker only: the target with its sealed parts opened; null when it is gone or its
     * parts cannot be opened (another installation key).
     *
     * @return array{id: int, kind: string, url: string, topic: string, token: string, secret: string}|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->table('notification_targets')->where('id', $id)->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        try {
            $config = json_decode((string) service('encrypter')->decrypt((string) base64_decode((string) $row['config'], true)), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            log_message('warning', 'A notification target cannot be read: ' . $e::class);

            return null;
        }

        return [
            'id'     => (int) $row['id'],
            'kind'   => (string) $row['kind'],
            'url'    => (string) ($config['url'] ?? ''),
            'topic'  => (string) ($config['topic'] ?? ''),
            'token'  => (string) ($config['token'] ?? ''),
            'secret' => (string) ($config['secret'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $input kind, url, topic (ntfy), token (ntfy, optional), secret (webhook, optional), events (list)
     *
     * @return list<string> why it was refused; empty when added
     */
    public function add(int $actorId, array $input, ?string $address = null): array
    {
        $kind   = (string) ($input['kind'] ?? '');
        $url    = self::validUrl(trim((string) ($input['url'] ?? '')));
        $topic  = trim((string) ($input['topic'] ?? ''));
        $token  = trim((string) ($input['token'] ?? ''));
        $secret = (string) ($input['secret'] ?? '');
        $events = is_array($input['events'] ?? null) ? array_values(array_intersect(self::EVENTS, $input['events'])) : [];
        $errors = [];

        if (count($this->all()) >= self::MAX) {
            return [lang('Admin.integrations.targets.errMany', [self::MAX])];
        }

        if (! in_array($kind, self::KINDS, true)) {
            $errors[] = lang('Admin.integrations.targets.errKind');
        }

        if ($url === null) {
            $errors[] = lang('Admin.integrations.targets.errUrl');
        }

        if ($kind === 'ntfy' && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $topic) !== 1) {
            $errors[] = lang('Admin.integrations.targets.errTopic');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $token . $secret) === 1 || strlen($token) > self::MAX_SECRET || strlen($secret) > self::MAX_SECRET) {
            $errors[] = lang('Admin.integrations.targets.errSecret');
        }

        if ($events === []) {
            $errors[] = lang('Admin.integrations.targets.errEvents');
        }

        if ($errors !== []) {
            return $errors;
        }

        $config = $kind === 'ntfy'
            ? ['url' => $url, 'topic' => $topic, 'token' => $token]
            : ['url' => $url, 'secret' => $secret];

        try {
            $sealed = base64_encode((string) service('encrypter')->encrypt(json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        } catch (Throwable $e) {
            log_message('error', 'A notification target could not be sealed: ' . $e::class);

            return [lang('Admin.integrations.targets.errKey')];
        }

        $host = (string) parse_url((string) $url, PHP_URL_HOST);
        $port = parse_url((string) $url, PHP_URL_PORT);

        $this->db->table('notification_targets')->insert([
            'kind'   => $kind,
            'host'   => mb_substr($host . ($port === null ? '' : ':' . $port), 0, 300),
            'config' => $sealed,
            'events' => json_encode($events, JSON_THROW_ON_ERROR),
        ]);
        $this->audit->record('integrations.target_added', $actorId, address: $address, context: ['id' => (int) $this->db->insertID(), 'kind' => $kind, 'host' => $host, 'events' => implode(',', $events)]);

        return [];
    }

    public function remove(int $actorId, int $id, ?string $address = null): bool
    {
        $this->db->table('notification_targets')->where('id', $id)->delete();

        if ($this->db->affectedRows() === 0) {
            return false;
        }

        $this->audit->record('integrations.target_removed', $actorId, address: $address, context: ['id' => $id]);

        return true;
    }

    /** @param string|null $error short and without addresses: an HTTP status or "unreachable" */
    public function recordOutcome(int $id, ?string $error): void
    {
        $this->db->table('notification_targets')->where('id', $id)->update([
            'last_status' => $error === null ? 'sent' : 'failed',
            'last_error'  => $error === null ? null : mb_substr($error, 0, 100),
            'last_at'     => Time::now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * An http or https address with a host and without user name, password or fragment, at most
     * 500 bytes; null otherwise.
     */
    public static function validUrl(string $url): ?string
    {
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || str_contains(substr($url, strpos($url, '//') + 2), '@')
        ) {
            return null;
        }

        return $url;
    }

    /** @return list<string> */
    private static function events(string $json): array
    {
        $list = json_decode($json, true);

        return is_array($list) ? array_values(array_intersect(self::EVENTS, $list)) : [];
    }
}
