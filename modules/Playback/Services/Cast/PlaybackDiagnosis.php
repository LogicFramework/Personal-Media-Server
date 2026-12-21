<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Cast;

use CodeIgniter\Shield\Entities\User;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\MediaDetails;
use Modules\Library\Services\PlayableFiles;
use Modules\Playback\Services\Decision\CastDevice;
use Modules\Playback\Services\Decision\MediaInfoMapper;
use Modules\Playback\Services\Decision\PlaybackDecisionEngine;
use Modules\Playback\Services\Sessions\PlaybackAccess;

/**
 * What the server knows about one file and what it would do for each Cast reference device, for an
 * administrator who asks why something does not play. Reads the catalog only: no program runs.
 */
final class PlaybackDiagnosis
{
    public function __construct(
        private readonly PlayableFiles $files,
        private readonly MediaDetails $details,
        private readonly MediaInfoMapper $mapper,
        private readonly PlaybackDecisionEngine $engine,
    ) {
    }

    /**
     * @return array{file: array<string, mixed>, streams: list<array<string, mixed>>, decisions: array<string, array{mode: string, reasons: list<string>}>}|null null when the file is not there for this administrator
     */
    public function describe(User $administrator, int $fileId): ?array
    {
        try {
            $file = $this->files->find(PlaybackAccess::actor($administrator), $fileId);
        } catch (LibraryException) {
            return null;
        }

        $streams   = $this->details->streams($file->id);
        $decisions = [];

        if ($file->isProbed && $file->status === 'present') {
            $media = $this->mapper->map($file, $streams, $this->details->subtitles($file->id));

            foreach (CastDevice::cases() as $device) {
                $decision = $this->engine->decide($media, $device->profile());

                $decisions[$device->value] = [
                    'mode'    => $decision->mode->value,
                    'reasons' => array_map(static fn ($reason): string => $reason->value, $decision->reasons),
                ];
            }
        }

        return [
            'file'      => [
                'id'        => $file->id,
                'path'      => $file->relativePath,
                'rootKey'   => $file->rootKey,
                'status'    => $file->status,
                'probed'    => $file->isProbed,
                'container' => $file->container,
            ],
            'streams'   => array_map(static fn (array $s): array => [
                'kind'     => (string) $s['kind'],
                'index'    => (int) $s['stream_index'],
                'codec'    => (string) ($s['codec'] ?? ''),
                'profile'  => (string) ($s['profile'] ?? ''),
                'level'    => $s['level'] ?? null,
                'width'    => $s['width'] ?? null,
                'height'   => $s['height'] ?? null,
                'channels' => $s['channels'] ?? null,
                'language' => (string) ($s['language'] ?? ''),
            ], array_values(array_filter($streams, static fn (array $s): bool => in_array($s['kind'], ['video', 'audio'], true)))),
            'decisions' => $decisions,
        ];
    }
}
