<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Modules\Activity\Events\TasteChanged;
use Modules\Activity\Repositories\MarkRepository;

/**
 * Likes and dislikes of movies, shows and people, hidden titles and the titles a profile wants
 * on the server, by TMDB id. Who may mark what is the caller's check: a title or person the
 * account may see, or a title it was suggested. Every change announces TasteChanged.
 */
class TasteMarks
{
    private const KINDS = ['movie', 'show'];

    public function __construct(private readonly MarkRepository $marks)
    {
    }

    /**
     * @param string $kind "movie" or "show"
     * @param TitleMark|null $mark null clears what was said
     *
     * @throws InvalidArgumentException for another kind or an id that is not one
     */
    public function markTitle(int $profileId, string $kind, int $tmdbId, ?TitleMark $mark): void
    {
        $this->check($kind, $tmdbId);

        if ($mark === null) {
            $this->marks->clearTitle($profileId, $kind, $tmdbId);
        } else {
            $this->marks->setTitle($profileId, $kind, $tmdbId, $mark->value, Time::now('UTC'));
        }

        $this->changed($profileId);
    }

    /**
     * @param TitleMark|null $mark Like, Dislike, or null to clear
     *
     * @throws InvalidArgumentException for Hidden or an id that is not one
     */
    public function markPerson(int $profileId, int $tmdbId, ?TitleMark $mark): void
    {
        if ($tmdbId < 1 || $mark === TitleMark::Hidden) {
            throw new InvalidArgumentException('A person is liked or disliked.');
        }

        if ($mark === null) {
            $this->marks->clearPerson($profileId, $tmdbId);
        } else {
            $this->marks->setPerson($profileId, $tmdbId, $mark->value, Time::now('UTC'));
        }

        $this->changed($profileId);
    }

    /** @throws InvalidArgumentException for another kind or an id that is not one */
    public function want(int $profileId, string $kind, int $tmdbId): void
    {
        $this->check($kind, $tmdbId);
        $this->marks->want($profileId, $kind, $tmdbId, Time::now('UTC'));
        $this->changed($profileId);
    }

    /** @throws InvalidArgumentException for another kind or an id that is not one */
    public function unwant(int $profileId, string $kind, int $tmdbId): void
    {
        $this->check($kind, $tmdbId);
        $this->marks->unwant($profileId, $kind, $tmdbId);
        $this->changed($profileId);
    }

    public function titleMark(int $profileId, string $kind, int $tmdbId): ?TitleMark
    {
        $mark = $this->marks->titleMark($profileId, $kind, $tmdbId);

        return $mark === null ? null : TitleMark::from($mark);
    }

    public function personMark(int $profileId, int $tmdbId): ?TitleMark
    {
        $mark = $this->marks->personMark($profileId, $tmdbId);

        return $mark === null ? null : TitleMark::from($mark);
    }

    /**
     * @return array<string, array{mark: TitleMark, updatedAt: string}> keyed "movie:603", the latest first
     */
    public function titleMarks(int $profileId): array
    {
        $found = [];

        foreach ($this->marks->titles($profileId) as $row) {
            $found[$row['kind'] . ':' . $row['tmdb_id']] = ['mark' => TitleMark::from($row['mark']), 'updatedAt' => $row['updated_at']];
        }

        return $found;
    }

    /**
     * @return array<int, array{mark: TitleMark, updatedAt: string}> by TMDB id
     */
    public function personMarks(int $profileId): array
    {
        $found = [];

        foreach ($this->marks->people($profileId) as $row) {
            $found[$row['tmdb_id']] = ['mark' => TitleMark::from($row['mark']), 'updatedAt' => $row['updated_at']];
        }

        return $found;
    }

    /** @return list<array{kind: string, tmdbId: int, createdAt: string}> newest first */
    public function wanted(int $profileId): array
    {
        return array_map(
            static fn (array $row): array => ['kind' => $row['kind'], 'tmdbId' => $row['tmdb_id'], 'createdAt' => $row['created_at']],
            $this->marks->wanted($profileId),
        );
    }

    /** @return list<array{kind: string, tmdbId: int, profiles: int}> what every profile wants, the most wanted first */
    public function wantedByAll(): array
    {
        return array_map(
            static fn (array $row): array => ['kind' => $row['kind'], 'tmdbId' => $row['tmdb_id'], 'profiles' => $row['profiles']],
            $this->marks->wantedByAll(),
        );
    }

    /** Whether the profile marked or wanted something after this moment. */
    public function changedSince(int $profileId, \DateTimeInterface $since): bool
    {
        return $this->marks->changedSince($profileId, $since);
    }

    /** @return list<int> profiles that marked or wanted something at or after this moment */
    public function activeProfiles(\DateTimeInterface $since): array
    {
        return $this->marks->activeSince($since);
    }

    private function check(string $kind, int $tmdbId): void
    {
        if (! in_array($kind, self::KINDS, true) || $tmdbId < 1) {
            throw new InvalidArgumentException('Only movies and shows are marked.');
        }
    }

    private function changed(int $profileId): void
    {
        Events::trigger(TasteChanged::EVENT, new TasteChanged($profileId));
    }
}
