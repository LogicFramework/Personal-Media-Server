<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\AuditLog;

/**
 * What an account may see. Deny by default: no active grant, no content. Grants merge; removing
 * one keeps what another still allows. Scopes (contract §5):
 *
 *  - all         every library, including libraries made later
 *  - library     one library, including titles added later
 *  - movie       one movie
 *  - series      one series with every season and episode, also future ones
 *  - collection  the movies that are members of the collection now
 */
final class Grants
{
    public const SCOPES = ['all', 'library', 'movie', 'series', 'collection'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Members $members,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @param list<array{scope: string, scope_id?: int|null}> $scopes
     *
     * @return int how many were added (existing identical ones are kept)
     */
    public function add(int $userId, array $scopes, ?int $invitationId, ?int $expiresAt, string $label = ''): int
    {
        $added = 0;
        $now   = Time::now()->getTimestamp();

        foreach (self::clean($scopes) as $s) {
            $exists = $this->db->query(
                'SELECT id, expires_at, revoked_at FROM access_grants WHERE user_id = ? AND scope = ? AND COALESCE(scope_id, 0) = ? AND COALESCE(invitation_id, 0) = ?',
                [$userId, $s['scope'], $s['scope_id'] ?? 0, $invitationId ?? 0],
            )->getRowArray();

            if ($exists !== null) {
                // Accepting the same invitation again changes nothing; it never revives a revoked grant.
                continue;
            }

            $this->db->table('access_grants')->insert([
                'user_id'       => $userId,
                'invitation_id' => $invitationId,
                'scope'         => $s['scope'],
                'scope_id'      => $s['scope_id'] ?? null,
                'label'         => mb_substr($label, 0, 100),
                'created_at'    => $now,
                'expires_at'    => $expiresAt,
            ]);
            $added++;
        }

        return $added;
    }

    public function revoke(int $actorId, int $grantId, ?string $address = null): bool
    {
        $now = Time::now()->getTimestamp();
        $this->db->table('access_grants')->where('id', $grantId)->where('revoked_at', null)->update(['revoked_at' => $now]);
        $changed = $this->db->affectedRows() > 0;

        if ($changed) {
            $this->audit->record('grant.revoked', $actorId, address: $address, context: ['grant' => $grantId]);
        }

        return $changed;
    }

    /** Revokes every grant of the account (the account stays; it simply sees nothing). */
    public function revokeAll(int $actorId, int $userId, ?string $address = null): int
    {
        $this->db->table('access_grants')->where('user_id', $userId)->where('revoked_at', null)
            ->update(['revoked_at' => Time::now()->getTimestamp()]);
        $n = $this->db->affectedRows();
        $this->audit->record('grant.revoked_all', $actorId, address: $address, context: ['account' => $userId, 'count' => $n]);

        return $n;
    }

    /** @return list<array<string, mixed>> active grants, with a readable label of what they cover */
    public function active(int $userId): array
    {
        $now  = Time::now()->getTimestamp();
        $rows = $this->db->query(
            'SELECT * FROM access_grants WHERE user_id = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?) ORDER BY id',
            [$userId, $now],
        )->getResultArray();

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function all(int $userId): array
    {
        return $this->db->query('SELECT * FROM access_grants WHERE user_id = ? ORDER BY id', [$userId])->getResultArray();
    }

    /**
     * What the account may reach right now. A suspended or expired account reaches nothing.
     *
     * @return array{all: bool, libraries: list<int>, titles: list<int>, collections: list<int>, sources: list<array<string, mixed>>}
     */
    public function effective(int $userId): array
    {
        $out = ['all' => false, 'libraries' => [], 'titles' => [], 'collections' => [], 'sources' => []];

        if ($this->members->state($userId) !== 'active') {
            return $out;
        }

        foreach ($this->active($userId) as $g) {
            $out['sources'][] = [
                'grant_id'   => (int) $g['id'],
                'label'      => $this->describe($g['scope'], $g['scope_id'] === null ? null : (int) $g['scope_id']),
                'scope'      => $g['scope'],
                'scope_id'   => $g['scope_id'] === null ? null : (int) $g['scope_id'],
                'expires_at' => $g['expires_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $g['expires_at']),
            ];

            match ($g['scope']) {
                'all'        => $out['all'] = true,
                'library'    => $out['libraries'][] = (int) $g['scope_id'],
                'movie', 'series' => $out['titles'][] = (int) $g['scope_id'],
                'collection' => $out['collections'][] = (int) $g['scope_id'],
                default      => null,
            };
        }

        foreach (['libraries', 'titles', 'collections'] as $k) {
            $out[$k] = array_values(array_unique($out[$k]));
            sort($out[$k]);
        }

        return $out;
    }

    /**
     * A readable name of what a scope covers, for the administrator and the app.
     */
    public function describe(string $scope, ?int $id): string
    {
        if ($scope === 'all') {
            return lang('Access.scope.all');
        }

        $name = match ($scope) {
            'library'    => $this->db->table('libraries')->select('name')->where('id', $id)->get()->getRowArray()['name'] ?? null,
            'movie', 'series' => $this->db->table('titles')->select('name')->where('id', $id)->get()->getRowArray()['name'] ?? null,
            'collection' => $this->db->table('collections')->select('name')->where('id', $id)->get()->getRowArray()['name'] ?? null,
            default      => null,
        };

        return lang('Access.scope.' . $scope, [(string) ($name ?? ('#' . $id))]);
    }

    /**
     * @param list<array<string, mixed>> $scopes
     *
     * @return list<array{scope: string, scope_id: int|null}>
     *
     * @throws AccessException when a scope is unknown or names nothing that exists
     */
    public function validate(array $scopes): array
    {
        $clean = self::clean($scopes);

        foreach ($clean as $s) {
            $exists = match ($s['scope']) {
                'all'        => true,
                'library'    => $this->db->table('libraries')->where('id', $s['scope_id'])->countAllResults() > 0,
                'movie'      => $this->db->table('titles')->where('id', $s['scope_id'])->where('kind', 'movie')->countAllResults() > 0,
                'series'     => $this->db->table('titles')->where('id', $s['scope_id'])->where('kind', 'show')->countAllResults() > 0,
                'collection' => $this->db->table('collections')->where('id', $s['scope_id'])->countAllResults() > 0,
                default      => false,
            };

            if (! $exists) {
                throw AccessException::invalid(['scopes' => lang('Access.invite.errScopeMissing')]);
            }
        }

        return $clean;
    }

    /**
     * @param list<mixed> $scopes
     *
     * @return list<array{scope: string, scope_id: int|null}>
     */
    public static function clean(array $scopes): array
    {
        $out  = [];
        $seen = [];

        foreach ($scopes as $s) {
            $scope = is_array($s) ? ($s['scope'] ?? null) : null;

            if (! is_string($scope) || ! in_array($scope, self::SCOPES, true)) {
                throw AccessException::invalid(['scopes' => lang('Access.invite.errScope')]);
            }

            $id = $scope === 'all' ? null : (isset($s['scope_id']) && is_numeric($s['scope_id']) ? (int) $s['scope_id'] : 0);

            if ($scope !== 'all' && $id < 1) {
                throw AccessException::invalid(['scopes' => lang('Access.invite.errScope')]);
            }

            if (! isset($seen[$scope . ':' . $id])) {
                $seen[$scope . ':' . $id] = true;
                $out[]                    = ['scope' => $scope, 'scope_id' => $id];
            }
        }

        return $out;
    }
}
