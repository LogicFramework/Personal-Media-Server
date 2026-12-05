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
        $opening = service('viewing')->opening(service('activeProfile')->current($account)->id, $file->id);

        return view('Modules\Playback\Views\player', [
            'title'     => $name,
            'name'      => $name,
            'fileId'    => $file->id,
            'libraryId' => (int) service('mediaDetails')->file($file->id)['library_id'],
            'startMs'   => $opening['position_ms'],
            // What the player asks about when the file ends (docs/API.md, Activity).
            'titleId'        => $opening['title_id'],
            'nextPartFileId' => $opening['next_part_file_id'],
        ]);
    }
}
