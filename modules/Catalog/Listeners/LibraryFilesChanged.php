<?php

declare(strict_types=1);

namespace Modules\Catalog\Listeners;

use Modules\Catalog\Jobs\LinkRequest;
use Modules\Library\Events\LibraryChanges;

/**
 * Answers "library_files_changed". It runs inside the scan job, so it only
 * queues work. Missing and removed files need none: the links of missing files
 * stay, and those of removed entries are deleted with them.
 */
final class LibraryFilesChanged
{
    public static function handle(LibraryChanges $changes): void
    {
        if ($changes->added !== [] || $changes->changed !== [] || $changes->moved !== []) {
            LinkRequest::push($changes->libraryId);
        }
    }
}
