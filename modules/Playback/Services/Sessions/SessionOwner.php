<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

/** Whom a session is for and which scanned file it plays. */
final readonly class SessionOwner
{
    /**
     * @param string      $mark       see PlaybackAccess::mark()
     * @param string|null $webSession see WebSession; the browser that asked
     */
    public function __construct(
        public int $userId,
        public int $profileId,
        public int $mediaFileId,
        public string $mark,
        public ?string $webSession = null,
    ) {
    }
}
