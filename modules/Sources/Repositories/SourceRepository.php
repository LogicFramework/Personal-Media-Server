<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;

/**
 * The sources themselves; for now only what other parts of the module ask of them.
 */
final class SourceRepository extends Repository
{
    /** Whether an administrator allowed this source's pages to be sent to an AI provider. */
    public function aiAllowed(int $sourceId): bool
    {
        $row = $this->row('SELECT ai_allowed FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        return $row !== null && ($row['ai_allowed'] === true || $row['ai_allowed'] === 't');
    }

    public function allowAi(int $sourceId, bool $allowed): void
    {
        $this->execute('UPDATE ' . $this->table('external_sources') . ' SET ai_allowed = ? WHERE id = ?', [$allowed ? 'true' : 'false', $sourceId]);
    }

    /** Why a source's files may be downloaded; an administrator picks one when authorizing. */
    public const BASES = ['own_server', 'licence', 'public_domain', 'permission'];

    /**
     * An administrator's decision that files of this source may be downloaded, and from which
     * hosts. Nothing but an administrator's action calls this: discovery, AI output and page
     * text never do.
     *
     * @param list<string> $hosts host names files may come from
     *
     * @throws \InvalidArgumentException for an unknown basis or an unusable host
     */
    public function authorizeDownload(int $sourceId, int $adminId, string $basis, array $hosts): void
    {
        if (! in_array($basis, self::BASES, true) || $hosts === []) {
            throw new \InvalidArgumentException('A download needs a recorded basis and at least one host.');
        }

        try {
            $clean = self::hosts($hosts);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('A download needs host names.');
        }

        $this->execute(
            'UPDATE ' . $this->table('external_sources') . ' SET download_authorized = true, authorization_basis = ?, authorized_by = ?, authorized_at = now(), download_hosts = ?::jsonb WHERE id = ?',
            [$basis, $adminId, json_encode($clean, JSON_THROW_ON_ERROR), $sourceId],
        );
    }

    /**
     * @param list<string> $hosts
     *
     * @return list<string> lower case, without duplicates
     *
     * @throws \InvalidArgumentException for anything that is not a host name
     */
    public static function hosts(array $hosts): array
    {
        $clean = [];

        foreach ($hosts as $host) {
            $host = strtolower(trim($host));

            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) !== 1) {
                throw new \InvalidArgumentException('Not a host name: ' . $host);
            }

            $clean[$host] = $host;
        }

        return array_values($clean);
    }

    public function revokeDownload(int $sourceId): void
    {
        $this->execute('UPDATE ' . $this->table('external_sources') . ' SET download_authorized = false WHERE id = ?', [$sourceId]);
    }

    /**
     * @return array{authorized: bool, basis: ?string, authorizedBy: ?int, hosts: list<string>}|null
     */
    public function downloadTerms(int $sourceId): ?array
    {
        $row = $this->row('SELECT download_authorized, authorization_basis, authorized_by, download_hosts FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        if ($row === null) {
            return null;
        }

        return [
            'authorized'   => $row['download_authorized'] === true || $row['download_authorized'] === 't',
            'basis'        => $row['authorization_basis'] === null ? null : (string) $row['authorization_basis'],
            'authorizedBy' => $row['authorized_by'] === null ? null : (int) $row['authorized_by'],
            'hosts'        => array_values(array_map('strval', (array) json_decode((string) $row['download_hosts'], true, 8, JSON_THROW_ON_ERROR))),
        ];
    }
}
