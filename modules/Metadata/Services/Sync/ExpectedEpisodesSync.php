<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use Closure;
use Modules\Catalog\Services\ExpectedEpisode;
use Modules\Catalog\Services\ExpectedEpisodes;
use Modules\Catalog\Services\ExpectedShow;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Services\MetadataProvider;
use Psr\Log\LoggerInterface;

/**
 * Asks TMDB which episodes the shows of the library have, so that the administrator can see which
 * aired ones have no file (ADM-06). A show is asked about daily while something airs or is not yet
 * dated, monthly otherwise; of its seasons only the newest, the ones whose number of episodes
 * changed and the ones not stored yet. Writes nothing about files.
 */
class ExpectedEpisodesSync
{
    private const BATCH = 10;

    private const MAX_NAME = 200;

    public function __construct(
        private readonly ExpectedEpisodes $expected,
        private readonly MetadataProvider $provider,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param Closure(): void $tick called before each show; may throw to stop
     *
     * @throws \Modules\Metadata\Exceptions\MetadataException when TMDB cannot be asked now; the rest stays waiting
     */
    public function run(Closure $tick): void
    {
        $seen = [];

        // What is handled leaves the list, so the next run goes on from here.
        while (($batch = array_filter($this->expected->due(self::BATCH), static fn (ExpectedShow $s): bool => ! isset($seen[$s->id]))) !== []) {
            foreach ($batch as $show) {
                $tick();
                $seen[$show->id] = true;
                $this->check($show);
            }
        }
    }

    private function check(ExpectedShow $show): void
    {
        try {
            $details = $this->provider->show($show->tmdbId);
        } catch (NotFoundException | InvalidResponseException $e) {
            // Left as it is, and asked again in a month.
            $this->logger->warning("The episodes of show title {$show->id} are not available: {$e->getMessage()}");
            $this->expected->store($show, [], array_keys($show->seasons));

            return;
        }

        $listed  = [];
        $newest  = null;

        foreach ($details->seasons as $summary) {
            $listed[] = $summary->seasonNumber;
            $newest   = $summary->seasonNumber >= 1 ? max($newest ?? 1, $summary->seasonNumber) : $newest;
        }

        $seasons = [];

        foreach ($details->seasons as $summary) {
            $number = $summary->seasonNumber;

            if ($number < 1 || ! $this->wanted($show, $number, $summary->episodeCount, $number === $newest)) {
                continue;
            }

            try {
                $season = $this->provider->season($show->tmdbId, $number);
            } catch (NotFoundException | InvalidResponseException $e) {
                $this->logger->warning("The episodes of season {$number} of show title {$show->id} are not available: {$e->getMessage()}");

                continue;
            }

            $seasons[$number] = array_map(fn (EpisodeDetails $e): ExpectedEpisode => new ExpectedEpisode(
                $number,
                $e->episodeNumber,
                $this->clipped($e->name),
                $this->date($e->airDate),
            ), array_values(array_filter($season->episodes, static fn (EpisodeDetails $e): bool => $e->episodeNumber >= 1)));
        }

        $this->expected->store($show, $seasons, $listed);
    }

    /** A season is asked for when it is not stored, is the newest, or has another number of episodes than stored. */
    private function wanted(ExpectedShow $show, int $number, int $count, bool $newest): bool
    {
        $stored = $show->seasons[$number] ?? null;

        if ($stored === null) {
            // A season TMDB announced without episodes has nothing to ask for yet.
            return $count > 0;
        }

        return $newest || $stored !== $count;
    }

    private function clipped(string $name): string
    {
        return mb_substr(trim($name), 0, self::MAX_NAME);
    }

    private function date(?string $date): ?string
    {
        return $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
