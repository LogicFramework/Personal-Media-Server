<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * Which media files an account may play right now (docs/SECURITY.md, Playback
 * authorization). Asked again for every media request, so that a change of
 * sharing, folders or a library takes effect at once.
 */
class PlayableFiles
{
    public function __construct(
        private readonly LibraryAccess $access,
        private readonly MediaDetails $details,
        private readonly FolderAccess $folders,
    ) {
    }

    /**
     * @throws LibraryException when the file does not exist or the account may not play it:
     *                          the library is not visible to it or is disabled, its owner
     *                          no longer has the folder, or what it shows is above the
     *                          account's age limit.
     */
    public function find(Actor $actor, int $mediaFileId): PlayableFile
    {
        $row     = $this->details->file($mediaFileId) ?? throw new LibraryException('unknownLibrary');
        $library = $this->access->view($actor, (int) $row['library_id']);

        // Owners and administrators still see a disabled library, but nothing plays from it.
        if (! $library->enabled) {
            throw new LibraryException('disabled');
        }

        $this->folders->assertFolderGranted($library, $row['root_key'], $row['folder_path']);

        // Above the age limit the file is as unknown as one of a library the account cannot see.
        if ($this->access->withinAgeLimit($actor, [$mediaFileId]) === []) {
            throw new LibraryException('unknownLibrary');
        }

        return new PlayableFile(
            (int) $row['id'],
            $row['root_key'],
            ltrim($row['folder_path'] . '/' . $row['relative_path'], '/'),
            $row['status'],
            $row['probed_at'] !== null && $row['container'] !== null,
            $row['container'],
            $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
        );
    }
}
