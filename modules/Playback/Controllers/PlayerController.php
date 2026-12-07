<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Modules\Library\Services\LibraryException;
use Modules\Playback\Services\PlaybackAccess;

/**
 * The web player page of one scanned file. The page itself holds no grant: its
 * scripts create the session through /api/v1/playback.
 */
class PlayerController extends BaseController
{
    public function show(string $id): string
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();
        // Longer numbers than any id would overflow, in PHP and in PostgreSQL.
        $fileId = strlen($id) <= 18 ? (int) $id : 0;

        try {
            $file = service('playableFiles')->find(PlaybackAccess::actor($account), $fileId);
        } catch (LibraryException) {
            // Unknown, not shared with this account or disabled: the same answer.
            throw PageNotFoundException::forPageNotFound();
        }

        // A file that is missing or not read yet gets a page too: the player says why.
        $name = basename($file->relativePath);
        // The route filter guarantees a selected profile.
        $profileId = service('activeProfile')->current($account)->id;
        $opening   = service('viewing')->opening($profileId, $file->id);
        $around    = service('viewing')->neighbours(PlaybackAccess::actor($account), $profileId, $file->id);

        return view('Modules\Playback\Views\player', [
            'title'     => $name,
            'name'      => $name,
            'fileId'    => $file->id,
            'libraryId' => (int) service('mediaDetails')->file($file->id)['library_id'],
            'startMs'   => $opening['position_ms'],
            // What the player asks about when the file ends (docs/API.md, Activity).
            'titleId'        => $opening['title_id'],
            'cover'          => service('playerCover')->urlOf(PlaybackAccess::actor($account), $opening['title_id']),
            'nextPartFileId' => $opening['next_part_file_id'],
            // The episodes either side, when the file plays an episode of a show.
            'previous'       => $this->episodeLink($around['previous']),
            'next'           => $this->episodeLink($around['next']),
        ]);
    }

    /**
     * @param array<string, mixed>|null $entry
     *
     * @return array{fileId: int, label: string}|null null when there is no such episode or no file to play
     */
    private function episodeLink(?array $entry): ?array
    {
        if ($entry === null || $entry['media_file_id'] === null) {
            return null;
        }

        $title = $entry['title'];
        $name  = trim((string) $title['name']);
        $label = lang('Playback.player.episodeLabel', [(string) $title['season_number'], (string) $title['episode_number']]);

        return ['fileId' => (int) $entry['media_file_id'], 'label' => $name === '' ? $label : $label . ' · ' . $name];
    }
}
