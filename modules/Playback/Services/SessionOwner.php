<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

/** Whom a session is for and which scanned file it plays. */
final readonly class SessionOwner
{
    /**
     * @param string $mark see PlaybackAccess::mark()
     */
    public function __construct(
        public int $userId,
        public int $profileId,
        public int $mediaFileId,
        public string $mark,
    ) {
    }
}
