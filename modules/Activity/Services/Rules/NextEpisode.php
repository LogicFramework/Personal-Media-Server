<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

/**
 * The episode offered when one ends (ACT-05). Watched episodes are offered too,
 * so rewatching runs straight through; missing ones are skipped.
 */
final class NextEpisode
{
    /**
     * The playable episode before one, for a "previous" button. Episodes that
     * share the file being played are skipped, like in after().
     */
    public function before(ShowEpisodes $show, int $titleId, ?int $playedFileId = null): ?Episode
    {
        foreach ($show->preceding($titleId) as $episode) {
            if (! $episode->isPlayable()) {
                continue;
            }

            if ($playedFileId !== null && in_array($playedFileId, $episode->fileIds, true)) {
                continue;
            }

            return $episode;
        }

        return null;
    }

    /** @param int|null $playedFileId the file just played; the other episodes it holds are skipped */
    public function after(ShowEpisodes $show, int $titleId, ?int $playedFileId = null): ?Episode
    {
        foreach ($show->following($titleId) as $episode) {
            if (! $episode->isPlayable()) {
                continue;
            }

            if ($playedFileId !== null && in_array($playedFileId, $episode->fileIds, true)) {
                continue;
            }

            return $episode;
        }

        return null;
    }
}
