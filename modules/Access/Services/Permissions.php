<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\I18n\Time;

/**
 * Effective permissions of an account now (contract §5): content scope with its sources, limits
 * and membership state. The playback and catalogue code asks the same objects, so what an app is
 * told is what the server enforces.
 */
final class Permissions
{
    public function __construct(
        private readonly Members $members,
        private readonly Grants $grants,
    ) {
    }

    /** @return array<string, mixed> */
    public function describe(int $userId): array
    {
        $row   = $this->members->byUser($userId);
        $state = $this->members->state($userId);

        if ($this->members->isAdmin($userId)) {
            return [
                'access'     => ['all' => true, 'libraries' => [], 'titles' => [], 'collections' => [], 'sources' => []],
                'limits'     => ['max_streams' => null, 'max_devices' => null, 'max_height' => null, 'transcoding' => true, 'download' => true, 'max_age' => null, 'unrated' => true],
                'membership' => ['state' => $state === 'suspended' ? 'suspended' : 'active', 'access_expires_at' => null],
            ];
        }

        return [
            'access'     => $this->grants->effective($userId),
            'limits'     => [
                'max_streams' => $row['max_streams'] === null ? null : (int) $row['max_streams'],
                'max_devices' => $row['max_devices'] === null ? null : (int) $row['max_devices'],
                'max_height'  => $row['max_height'] === null ? null : (int) $row['max_height'],
                'transcoding' => (bool) $row['allow_transcoding'],
                'download'    => (bool) $row['allow_download'],
                'max_age'     => $row['max_age'] === null ? null : (int) $row['max_age'],
                'unrated'     => (bool) $row['allow_unrated'],
            ],
            'membership' => [
                'state'             => $state,
                'access_expires_at' => $row['access_expires_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['access_expires_at']),
            ],
        ];
    }

    /** @return array{state: string, access_expires_at: string|null} */
    public function membership(int $userId): array
    {
        return $this->describe($userId)['membership'];
    }

    public function now(): int
    {
        return Time::now()->getTimestamp();
    }
}
