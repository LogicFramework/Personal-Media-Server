<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;

/**
 * Turns what the pages show into the JSON of the API (docs/API.md). Pictures
 * are addresses that work without a sign-in, for the account that asked.
 */
class ApiPresenter
{
    public function __construct(private readonly Artwork $artwork)
    {
    }

    /**
     * @param string|null $address of a picture, as a page uses it
     */
    public function image(?string $address, int $accountId): ?string
    {
        return $address === null ? null : $this->artwork->signed($address, $accountId);
    }

    /** @return array<string, mixed> */
    public function card(Card $card, int $accountId): array
    {
        return [
            'id'                 => $card->id,
            'kind'               => $card->kind->value,
            'name'               => $card->name,
            'year'               => $card->year,
            'poster'             => $this->image($card->poster, $accountId),
            'state'              => $card->state->value,
            'percent'            => $card->percent,
            'position_ms'        => $card->positionMs,
            'duration_ms'        => $card->durationMs,
            'remaining_episodes' => $card->remaining,
            'resolution'         => $card->resolution,
            'media_file_id'      => $card->playFileId,
            'season_number'      => $card->seasonNumber,
            'episode_number'     => $card->episodeNumber,
            'show_id'            => $card->kind === TitleKind::Episode ? $card->dismissId : null,
        ];
    }

    /** @return array<string, mixed> */
    public function collection(CollectionCard $card, int $accountId): array
    {
        return [
            'id'      => $card->id,
            'name'    => $card->name,
            'poster'  => $this->image($card->poster, $accountId),
            'state'   => $card->state->value,
            'movies'  => $card->parts,
            'watched' => $card->watched,
        ];
    }

    /**
     * A title by name only.
     *
     * @param Title|null $show of a season or episode
     *
     * @return array<string, mixed>
     */
    public function ref(Title $title, ?Title $show): array
    {
        return [
            'id'             => $title->id,
            'kind'           => $title->kind->value,
            'name'           => $title->name,
            'year'           => $title->releaseYear(),
            'season_number'  => $title->seasonNumber,
            'episode_number' => $title->episodeNumber,
            'show'           => $show === null ? null : ['id' => $show->id, 'name' => $show->name, 'year' => $show->releaseYear()],
        ];
    }
}
