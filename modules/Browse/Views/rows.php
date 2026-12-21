<?php
/** The compact list view. Variables: $cards, loaded in detail. */

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\TitleKind;

?>
<ul class="list-group">
    <?php foreach ($cards as $card): ?>
        <li class="list-group-item pms-line">
            <span class="pms-art pms-thumb pms-art-<?= art_tone($card->name) ?>">
                <?php if ($card->poster !== null): ?>
                    <img src="<?= esc($card->poster, 'attr') ?>" alt="" loading="lazy" decoding="async">
                <?php else: ?>
                    <?= icon($card->kind === TitleKind::Movie ? 'movie' : 'tv') ?>
                <?php endif ?>
            </span>
            <div class="pms-line-text">
                <a class="d-block text-break" href="<?= esc($card->url) ?>" dir="auto"><?= esc($card->name) ?></a>
                <span class="d-flex flex-wrap align-items-center column-gap-3 small text-body-secondary">
                    <?php if ($card->year !== null): ?>
                        <span><?= $card->year ?></span>
                    <?php endif ?>
                    <?php if ($card->kind === TitleKind::Movie && $card->durationMs !== null): ?>
                        <span><?= esc(lang('Catalog.minutes', [max(1, (int) round($card->durationMs / 60000))])) ?></span>
                    <?php endif ?>
                    <?php if ($card->resolution !== null): ?>
                        <span><?= esc($card->resolution) ?></span>
                    <?php endif ?>
                    <span class="d-inline-flex align-items-center gap-1">
                        <?php if ($card->state === WatchState::Watched): ?>
                            <?= icon('check') ?>
                        <?php endif ?>
                        <?= esc(match (true) {
                            $card->minutesLeft !== null                                      => lang('Browse.minutesLeft', [$card->minutesLeft]),
                            $card->kind === TitleKind::Show && $card->state !== WatchState::Watched => lang('Browse.episodesLeft', [$card->remaining]),
                            default                                                          => lang('Browse.' . $card->state->value),
                        }) ?>
                    </span>
                </span>
                <?php if ($card->percent !== null): ?>
                    <progress class="pms-progress pms-progress-line" max="100" value="<?= $card->percent ?>" aria-hidden="true"></progress>
                <?php endif ?>
            </div>
            <?php if ($card->playFileId !== null): ?>
                <a class="btn btn-quiet pms-quick" href="/play/<?= $card->playFileId ?>"
                   aria-label="<?= esc(lang($card->percent === null ? 'Browse.playTitle' : 'Browse.resumeTitle', [$card->name]), 'attr') ?>"><?= icon('play') ?></a>
            <?php endif ?>
        </li>
    <?php endforeach ?>
</ul>
