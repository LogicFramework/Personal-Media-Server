<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Review;

use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogCorrection;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\CorrectionException;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Services\AuditLog;
use Modules\Library\Services\Actor;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchRequest;

/**
 * What a person does with a movie or show: finding it, saying which record it
 * is, editing it and having it looked up again (REC-05, REC-06). The pages and
 * the API share it. A decision is audited. Who may decide is for the routes.
 */
class TitleReview
{
    private const MAX_QUERY = 200;

    private const FOUND_LIMIT = 50;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly CatalogBrowser $browser,
        private readonly CatalogCorrection $edits,
        private readonly TitleCorrections $corrections,
        private readonly CatalogMetadata $metadata,
        private readonly AuditLog $audit,
        private readonly Metadata $config,
    ) {
    }

    /** A movie or show the account may see; null for anything else. */
    public function title(Actor $actor, int $titleId): ?Title
    {
        $title = $this->catalog->find($actor, $titleId);

        return $title === null || $title->parentId !== null ? null : $title;
    }

    /**
     * @return array<int, string> the names of the files of a movie or show, by file id
     */
    public function filesOf(Title $title): array
    {
        $files = [];

        if ($title->kind === TitleKind::Movie) {
            foreach ($this->catalog->filesOf($title) as $entry) {
                $files[$entry->file->id] = $entry->file->name;
            }

            return $files;
        }

        foreach ($this->catalog->seasonsOf($title) as $episodes) {
            foreach ($episodes as ['files' => $entries]) {
                foreach ($entries as $entry) {
                    $files[$entry->file->id] = $entry->file->name;
                }
            }
        }

        return $files;
    }

    /**
     * Movies and shows by name, movies first.
     *
     * @return list<Title> none for an empty text
     */
    public function find(Actor $actor, string $text): array
    {
        $text = mb_substr(trim($text), 0, self::MAX_QUERY);

        if ($text === '') {
            return [];
        }

        $hits = $this->browser->search($actor, $text, self::FOUND_LIMIT, 0);

        return array_slice([...$hits->movies, ...$hits->shows], 0, self::FOUND_LIMIT);
    }

    /**
     * @throws CorrectionException
     */
    public function choose(int $actorId, int $titleId, int $tmdbId, ?string $address): void
    {
        $this->corrections->choose($titleId, $tmdbId);
        FetchRequest::push();
        $this->record($actorId, 'record', $titleId, $address);
    }

    /**
     * @throws CorrectionException
     */
    public function merge(int $actorId, int $titleId, int $intoId, ?string $address): void
    {
        $this->corrections->merge($titleId, $intoId);
        $this->record($actorId, 'merge', $titleId, $address);
    }

    /**
     * @throws CorrectionException
     */
    public function withoutRecord(int $actorId, int $titleId, ?string $address): void
    {
        $this->corrections->withoutRecord($titleId);
        $this->record($actorId, 'no_record', $titleId, $address);
    }

    /**
     * @throws CorrectionException
     */
    public function automatic(int $actorId, int $titleId, ?string $address): void
    {
        $this->corrections->automatic($titleId);
        $this->record($actorId, 'automatic', $titleId, $address);
    }

    /**
     * @param string|null $name     null leaves the name as it is
     * @param string|null $overview null leaves the description as it is
     *
     * @throws CorrectionException
     */
    public function edit(int $actorId, int $titleId, ?string $name, ?string $overview, ?string $address): void
    {
        $this->edits->edit($titleId, $name, $overview);
        $this->record($actorId, 'edit', $titleId, $address);
    }

    /**
     * Sets a title's content rating by hand (PRO-05, REC-07).
     *
     * @param string|null $label as shown; null or empty for none
     * @param int|null    $age   0 to 18; null to read it from the label
     *
     * @throws CorrectionException
     */
    public function rate(int $actorId, int $titleId, ?string $label, ?int $age, ?string $address): void
    {
        $this->edits->rate($titleId, $label, $age);
        $this->record($actorId, 'rating', $titleId, $address);
    }

    /**
     * Gives a title's content rating back to TMDB and asks for it to be looked up again.
     *
     * @throws CorrectionException
     */
    public function automaticRating(int $actorId, Title $top, ?string $address): void
    {
        $this->edits->automaticRating($top->id);

        if ($this->canRefresh()) {
            $this->refresh($top);
        }

        $this->record($actorId, 'automatic_rating', $top->id, $address);
    }

    public function ratingLocked(Title $top): bool
    {
        return $this->edits->ratingLocked($top->id);
    }

    /** Whether anything can be looked up: there is a TMDB token. */
    public function canRefresh(): bool
    {
        return $this->config->token() !== '';
    }

    /**
     * Asks for a movie or show to be looked up again.
     *
     * @return bool false when there is nothing to ask about
     */
    public function refresh(Title $top): bool
    {
        if (! $this->metadata->requestRefresh($top->id)) {
            return false;
        }

        FetchRequest::push();

        return true;
    }

    private function record(int $actorId, string $action, int $titleId, ?string $address): void
    {
        $this->audit->record(
            'catalog.corrected',
            $actorId,
            address: $address,
            context: ['action' => $action, 'title_id' => $titleId],
        );
    }
}
