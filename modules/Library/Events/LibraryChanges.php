<?php

declare(strict_types=1);

namespace Modules\Library\Events;

/**
 * Payload of the "library_files_changed" event (docs/ARCHITECTURE.md section 3).
 * All lists hold media_files ids.
 */
final readonly class LibraryChanges
{
    public const EVENT = 'library_files_changed';

    /**
     * @param list<int> $added    Recognized for the first time.
     * @param list<int> $changed  Same path, new content or a full rescan.
     * @param list<int> $moved    Same content under a new path; the id is kept.
     * @param list<int> $missing  No longer found; nothing was deleted.
     * @param list<int> $restored Found again unchanged.
     * @param list<int> $removed  Deleted from the catalog on an administrator's request.
     */
    public function __construct(
        public int $libraryId,
        public array $added = [],
        public array $changed = [],
        public array $moved = [],
        public array $missing = [],
        public array $restored = [],
        public array $removed = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [...$this->added, ...$this->changed, ...$this->moved, ...$this->missing, ...$this->restored, ...$this->removed] === [];
    }
}
