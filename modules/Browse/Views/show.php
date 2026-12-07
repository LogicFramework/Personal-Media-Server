<?php
/** One show. Variables: those of TitlePages::show(), $nav and $correct. */

use Modules\Browse\Services\Card;

$seasonName = static fn (int $number): string => $number === 0 ? lang('Catalog.specials') : lang('Catalog.season', [$number]);
$mark       = ['from' => null, 'hint' => null, 'pressed' => null];
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<article class="pms-detail">
    <?= view('Modules\Browse\Views\heading', ['item' => $item, 'nav' => $nav, 'poster' => $poster, 'backdrop' => $backdrop, 'facts' => []], ['saveData' => false]) ?>

    <div id="actions">
        <?php if ($next !== null): ?>
            <a class="btn btn-primary btn-lg w-100" href="/play/<?= $next['fileId'] ?>">
                <?= icon('play') ?><?= esc(lang('Browse.title.next.' . $next['kind'], [lang('Browse.code', [(int) $next['title']->seasonNumber, (int) $next['title']->episodeNumber])])) ?>
            </a>
        <?php else: ?>
            <p class="alert alert-secondary mb-0"><?= esc(lang($enabled ? 'Browse.title.notPlayable' : 'Browse.title.disabled')) ?></p>
        <?php endif ?>
        <p class="small text-body-secondary mt-2 mb-0"><?= esc(lang('Browse.title.watchedOf', [$state['watched'], $state['episodes']])) ?></p>
        <div class="pms-actions mt-2 mb-3">
            <?php if ($state['state'] !== 'watched'): ?>
                <?= view('Modules\Browse\Views\mark', $mark + [
                    'titleId' => $item->id, 'action' => 'watched', 'value' => '1',
                    'label'   => lang('Browse.title.markShowWatched'), 'symbol' => 'check',
                ], ['saveData' => false]) ?>
            <?php endif ?>
            <?php if ($state['state'] !== 'unwatched'): ?>
                <?= view('Modules\Browse\Views\mark', $mark + [
                    'titleId' => $item->id, 'action' => 'watched', 'value' => '0',
                    'label'   => lang('Browse.title.markShowUnwatched'), 'symbol' => 'close',
                ], ['saveData' => false]) ?>
            <?php endif ?>
            <?= view('Modules\Browse\Views\mark', ['pressed' => $favorite] + $mark + [
                'titleId' => $item->id, 'action' => 'favorite', 'value' => $favorite ? '0' : '1',
                'label'   => lang('Browse.title.favorite'), 'symbol' => 'heart',
            ], ['saveData' => false]) ?>
            <?= view('Modules\Browse\Views\mark', ['pressed' => $listed] + $mark + [
                'titleId' => $item->id, 'action' => 'watchlist', 'value' => $listed ? '0' : '1',
                'label'   => lang('Browse.title.watchlist'), 'symbol' => 'bookmark',
            ], ['saveData' => false]) ?>
        </div>
    </div>

    <section id="episodes" aria-labelledby="season-heading">
        <nav aria-label="<?= esc(lang('Browse.title.seasons'), 'attr') ?>">
            <ul class="nav nav-pills gap-1">
                <?php foreach ($numbers as $number): ?>
                    <li class="nav-item">
                        <a class="nav-link<?= $number === $season ? ' active' : '' ?>" <?= $number === $season ? 'aria-current="page"' : '' ?>
                           href="/titles/<?= $item->id ?>?season=<?= $number ?>#episodes"><?= esc($seasonName($number)) ?></a>
                    </li>
                <?php endforeach ?>
            </ul>
        </nav>
        <h2 class="pms-section-title" id="season-heading"><?= esc($seasonName($season)) ?></h2>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php if ($seasonState['state'] !== 'watched'): ?>
                <?= view('Modules\Browse\Views\mark', $mark + [
                    'titleId' => $seasonId, 'action' => 'watched', 'value' => '1',
                    'label'   => lang('Browse.title.markSeasonWatched'), 'symbol' => 'check',
                ], ['saveData' => false]) ?>
            <?php endif ?>
            <?php if ($seasonState['state'] !== 'unwatched'): ?>
                <?= view('Modules\Browse\Views\mark', $mark + [
                    'titleId' => $seasonId, 'action' => 'watched', 'value' => '0',
                    'label'   => lang('Browse.title.markSeasonUnwatched'), 'symbol' => 'close',
                ], ['saveData' => false]) ?>
            <?php endif ?>
        </div>
        <ul class="list-group">
            <?php foreach ($episodes as ['episode' => $episode, 'files' => $episodeFiles]): ?>
                <?php
                $own                     = $progress[$episode->id] ?? null;
                $watched                 = $own?->state->value === 'watched';
                [$percent, $minutesLeft] = Card::position($own?->resumePositionMs() ?? 0, $own?->durationMs);
                $duration                = $episodeFiles[0]->file->durationMs ?? $episode->runtimeMs;
                $number                  = (int) $episode->episodeNumber;
                ?>
                <li class="list-group-item pms-episode" id="episode-<?= $episode->id ?>">
                    <div class="d-flex flex-wrap gap-3">
                        <?php if (isset($stills[$episode->id])): ?>
                            <span class="pms-art pms-still"><img src="<?= esc($stills[$episode->id], 'attr') ?>" alt="" loading="lazy" decoding="async"></span>
                        <?php endif ?>
                        <div class="pms-title-text">
                            <h3 class="h6 mb-1">
                                <?= esc(lang('Catalog.episode', [$number])) ?>
                                <?php if ($episode->name !== ''): ?>
                                    <span class="d-block fw-normal text-break" dir="auto"><?= esc($episode->name) ?></span>
                                <?php endif ?>
                            </h3>
                            <p class="d-flex flex-wrap align-items-center column-gap-3 small text-body-secondary mb-1">
                                <?php if ($duration !== null): ?>
                                    <span><?= esc(lang('Catalog.minutes', [max(1, (int) round($duration / 60000))])) ?></span>
                                <?php endif ?>
                                <?php if ($watched): ?>
                                    <span class="d-inline-flex align-items-center gap-1"><?= icon('check') ?><?= esc(lang('Browse.watched')) ?></span>
                                <?php elseif ($percent !== null): ?>
                                    <span><?= esc(lang('Browse.minutesLeft', [$minutesLeft])) ?></span>
                                <?php endif ?>
                            </p>
                            <?php if ($percent !== null): ?>
                                <progress class="pms-progress pms-progress-line" max="100" value="<?= $percent ?>" aria-hidden="true"></progress>
                            <?php endif ?>
                            <?php if ($episode->overview !== null && $episode->overview !== ''): ?>
                                <p class="small mb-1 text-break" dir="auto"><?= esc($episode->overview) ?></p>
                            <?php endif ?>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <?php if (isset($play[$episode->id])): ?>
                            <a class="btn btn-outline-primary" href="/play/<?= $play[$episode->id] ?>"
                               aria-label="<?= esc(lang($percent === null ? 'Browse.title.playEpisode' : 'Browse.title.resumeEpisode', [$number]), 'attr') ?>">
                                <?= icon('play') ?><?= esc(lang($percent === null ? 'Browse.play' : 'Browse.resume')) ?>
                            </a>
                        <?php endif ?>
                        <?= view('Modules\Browse\Views\mark', [
                            'titleId' => $episode->id, 'action' => 'watched', 'value' => $watched ? '0' : '1',
                            'pressed' => $watched, 'label' => lang('Browse.watched'), 'symbol' => 'check', 'from' => null,
                            'hint'    => lang('Browse.title.episodeWatched', [$number]),
                        ], ['saveData' => false]) ?>
                        <?php if ($percent !== null && ! $watched): ?>
                            <?= view('Modules\Browse\Views\mark', [
                                'titleId' => $episode->id, 'action' => 'watched', 'value' => '0',
                                'pressed' => null, 'label' => lang('Browse.title.markUnwatched'), 'symbol' => 'close', 'from' => null,
                                'hint'    => lang('Browse.title.markEpisodeUnwatched', [$number]),
                            ], ['saveData' => false]) ?>
                        <?php endif ?>
                    </div>
                    <details class="mt-1">
                        <summary class="small"><?= esc(lang('Browse.title.versions')) ?></summary>
                        <?= view('Modules\Browse\Views\files', ['files' => $episodeFiles, 'correct' => $correct, 'playable' => $enabled], ['saveData' => false]) ?>
                    </details>
                </li>
            <?php endforeach ?>
        </ul>
    </section>

    <?= view('Modules\Browse\Views\about', compact('item', 'genres', 'directors', 'actors', 'correct'), ['saveData' => false]) ?>
</article>
<?= $this->endSection() ?>
