<?php
/**
 * Poster card of a movie or show. Variables: $card, $quick (the picture plays at
 * once and the name below leads to the page) and, optionally, $select (a checkbox instead of the
 * link, for marking several at once).
 */

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\TitleKind;

$select = $select ?? false;
$plays  = $quick && $card->playFileId !== null;
$meta  = array_filter([
    $card->episode,
    match (true) {
        $card->minutesLeft !== null                                    => lang('Browse.minutesLeft', [$card->minutesLeft]),
        $card->state === WatchState::Partial && $card->remaining !== null => lang('Browse.episodesLeft', [$card->remaining]),
        default                                                        => (string) $card->year,
    },
], static fn (?string $part): bool => $part !== null && $part !== '');
?>
<div>
    <?php if ($select): ?>
        <label class="pms-card pms-card-select">
            <input class="form-check-input pms-card-check" type="checkbox" name="ids[]" value="<?= $card->id ?>">
    <?php else: ?>
        <a class="pms-card" href="<?= $plays ? '/play/' . $card->playFileId : esc($card->url) ?>"
           <?php if ($plays): ?>aria-label="<?= esc(lang($card->percent === null ? 'Browse.playTitle' : 'Browse.resumeTitle', [trim($card->name . ' ' . $card->episode)]), 'attr') ?>"<?php endif ?>>
    <?php endif ?>
        <span class="pms-art pms-art-<?= art_tone($card->name) ?>">
            <?php if ($card->poster !== null): ?>
                <img src="<?= esc($card->poster, 'attr') ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
                <span class="pms-art-name" aria-hidden="true" dir="auto"><?= esc($card->name) ?></span>
            <?php endif ?>
            <?php if ($card->state === WatchState::Watched): ?>
                <span class="pms-badge"><?= icon('check') ?><span class="visually-hidden"><?= esc(lang('Browse.watched')) ?></span></span>
            <?php elseif ($card->kind === TitleKind::Show && $card->remaining > 0 && ! $quick): ?>
                <span class="pms-badge"><span aria-hidden="true"><?= esc(lang('Browse.episodesLeftShort', [$card->remaining])) ?></span><span class="visually-hidden"><?= esc(lang('Browse.episodesLeft', [$card->remaining])) ?></span></span>
            <?php endif ?>
            <?php if ($plays): ?>
                <span class="pms-play-mark"><?= icon('play') ?></span>
            <?php endif ?>
            <?php if ($card->percent !== null): ?>
                <progress class="pms-progress" max="100" value="<?= $card->percent ?>" aria-hidden="true"></progress>
            <?php endif ?>
        </span>
        <?php if (! $plays): ?>
            <span class="pms-card-title" dir="auto"><?= esc($card->name) ?></span>
            <span class="pms-card-meta"><?= esc(implode(' · ', $meta)) ?><?php if ($card->rating !== null): ?> <span class="pms-rating"><?= esc($card->rating) ?></span><?php endif ?></span>
        <?php endif ?>
    <?= $select ? '</label>' : '</a>' ?>
    <?php if ($plays): ?>
        <?php // The picture plays; the name leads to the page, and what is rarely needed waits in a menu. ?>
        <div class="pms-card-foot">
            <a class="pms-card-text" href="<?= esc($card->url) ?>">
                <span class="pms-card-title" dir="auto"><?= esc($card->name) ?></span>
                <span class="pms-card-meta"><?= esc(implode(' · ', $meta)) ?><?php if ($card->rating !== null): ?> <span class="pms-rating"><?= esc($card->rating) ?></span><?php endif ?></span>
            </a>
            <?php if ($card->dismissId !== null): ?>
                <div class="dropdown">
                    <button type="button" class="btn btn-sm btn-quiet pms-card-menu" data-bs-toggle="dropdown"
                            data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false"
                            aria-label="<?= esc(lang('Browse.moreTitle', [$card->name]), 'attr') ?>"><?= icon('more') ?></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="<?= esc($card->url) ?>"><?= esc(lang('Browse.details')) ?></a></li>
                        <li>
                            <form method="post" action="/titles/<?= $card->dismissId ?>/continue/remove">
                                <?= csrf_field() ?>
                                <button type="submit" class="dropdown-item"><?= esc(lang('Browse.home.unwatched')) ?></button>
                            </form>
                        </li>
                    </ul>
                </div>
            <?php endif ?>
        </div>
    <?php endif ?>
</div>
