<?php
/** One show. Variables: those of TitlePages::show(), $nav, $correct, $episodeView and $episodeOrder. */

use Modules\Browse\Services\Card;

$seasonName = static fn (int $number): string => $number === 0 ? lang('Catalog.specials') : lang('Catalog.season', [$number]);
$mark       = ['from' => null, 'hint' => null, 'pressed' => null];
$missing  ??= [];
$translated ??= [];
$episodeView  = ($episodeView ?? 'list') === 'grid' ? 'grid' : 'list';
$episodeOrder = ($episodeOrder ?? 'desc') === 'asc' ? 'asc' : 'desc';
// Aired episodes with no entry at all are put among the others, in the order the person chose.
$listed = array_map(static fn (array $row): int => (int) $row['episode']->episodeNumber, $episodes);
$absent = array_filter($missing, static fn ($e): bool => ! in_array($e->episode, $listed, true));
$rows   = [];

foreach ($episodes as $row) {
    $rows[] = ['number' => (int) $row['episode']->episodeNumber, 'row' => $row];
}

foreach ($absent as $expected) {
    $rows[] = ['number' => (int) $expected->episode, 'absent' => $expected];
}

usort($rows, static fn (array $a, array $b): int => $episodeOrder === 'asc' ? $a['number'] <=> $b['number'] : $b['number'] <=> $a['number']);
// An episode that is not on the server has no picture of its own: the show's stands in.
$art       = ($backdrop ?? null) === null ? '' : '<img src="' . esc($backdrop, 'attr') . '" alt="" loading="lazy" decoding="async">';
$absentRow = static function ($expected) use ($art): string {
    $name = $expected->name !== '' ? $expected->name : lang('Catalog.episode', [$expected->episode]);

    return '<li class="list-group-item pms-episode pms-episode-absent" id="missing-' . $expected->episode . '">'
        . '<div class="pms-episode-lead"><span class="pms-art pms-still pms-still-empty" aria-hidden="true">' . $art . icon('download') . '</span></div>'
        . '<div class="pms-episode-text"><h3 class="h6 mb-1 text-break">'
        . '<span class="text-body-secondary" aria-hidden="true">' . $expected->episode . '.</span> '
        . '<span class="visually-hidden">' . esc(lang('Catalog.episode', [$expected->episode])) . ':</span>'
        . '<span dir="auto">' . esc($name) . '</span></h3>'
        . '<p class="d-flex flex-wrap align-items-center column-gap-3 small text-body-secondary mb-0">'
        . '<span class="pms-tag pms-tag-warning">' . esc(lang('Browse.title.notOnServer')) . '</span>'
        . ($expected->airDate !== null ? '<span>' . esc(lang('Browse.title.airedOn', [$expected->airDate])) . '</span>' : '')
        . '</p></div></li>';
};
?>
<?= $this->extend('layouts/main') ?>

<?php if (($poster ?? $backdrop ?? null) !== null): ?>
    <?= $this->section('ambient') ?><img src="<?= esc($poster ?? $backdrop, 'attr') ?>" alt="" decoding="async"><?= $this->endSection() ?>
<?php endif ?>

<?= $this->section('content') ?>
<article class="pms-detail">
    <?= view('Modules\Browse\Views\heading', ['item' => $item, 'nav' => $nav, 'poster' => $poster, 'backdrop' => $backdrop, 'logo' => $logo ?? null, 'extras' => $extras ?? [], 'facts' => []], ['saveData' => false]) ?>

    <div id="actions">
        <div class="pms-cta">
            <?php if ($next !== null): ?>
                <a class="btn btn-primary btn-lg" href="/play/<?= $next['fileId'] ?>">
                    <?= icon('play') ?><?= esc(lang('Browse.title.next.' . $next['kind'], [lang('Browse.code', [(int) $next['title']->seasonNumber, (int) $next['title']->episodeNumber])])) ?>
                </a>
            <?php endif ?>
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
            <?php if ($taste['offered']): ?>
                <?= view('Modules\Browse\Views\taste-buttons', ['action' => '/titles/' . $item->id . '/taste', 'mark' => $taste['mark']], ['saveData' => false]) ?>
            <?php endif ?>
        </div>
        <?php if ($next === null): ?>
            <p class="alert alert-secondary mt-2 mb-0"><?= esc(lang($enabled ? 'Browse.title.notPlayable' : 'Browse.title.disabled')) ?></p>
        <?php endif ?>
        <div class="pms-watched mt-3 mb-4">
            <p class="small text-body-secondary mb-1"><?= esc(lang('Browse.title.watchedOf', [$state['watched'], $state['episodes']])) ?></p>
            <?php if ($state['watched'] > 0): ?>
                <progress class="pms-progress pms-progress-line" max="<?= max(1, $state['episodes']) ?>" value="<?= $state['watched'] ?>" aria-hidden="true"></progress>
            <?php endif ?>
        </div>
    </div>

    <section id="episodes" aria-labelledby="season-heading">
        <h2 class="visually-hidden" id="season-heading"><?= esc($seasonName($season)) ?></h2>
        <?php // The chosen season is the lit tab; the view, the order and the season's mark stand beside the tabs. ?>
        <div class="pms-season-bar">
            <nav aria-label="<?= esc(lang('Browse.title.seasons'), 'attr') ?>">
                <ul class="nav nav-pills pms-seasons gap-1">
                    <?php foreach ($numbers as $number): ?>
                        <li class="nav-item">
                            <a class="nav-link<?= $number === $season ? ' active' : '' ?>" <?= $number === $season ? 'aria-current="page"' : '' ?>
                               href="/titles/<?= $item->id ?>?season=<?= $number ?>#episodes"><?= esc($seasonName($number)) ?></a>
                        </li>
                    <?php endforeach ?>
                </ul>
            </nav>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <form method="post" action="/titles/<?= $item->id ?>/episodes/layout" class="d-flex flex-wrap gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="season" value="<?= (int) $season ?>">
                    <div class="btn-group" role="group" aria-label="<?= esc(lang('Browse.title.episodeView'), 'attr') ?>">
                        <?php foreach (['list' => ['rows', 'list'], 'grid' => ['grid', 'dashboard']] as $choice => [$label, $symbol]): ?>
                            <button type="submit" name="view" value="<?= $choice ?>" class="btn btn-sm btn-quiet<?= $episodeView === $choice ? ' active' : '' ?>"
                                    aria-pressed="<?= $episodeView === $choice ? 'true' : 'false' ?>"
                                    aria-label="<?= esc(lang('Browse.list.' . $label), 'attr') ?>" title="<?= esc(lang('Browse.list.' . $label), 'attr') ?>"><?= icon($symbol) ?></button>
                        <?php endforeach ?>
                    </div>
                    <?php
                    // One button says the order in use and turns it round.
                    $orderNames = ['desc' => lang('Browse.title.newestFirst'), 'asc' => lang('Browse.title.oldestFirst')];
                    $otherOrder = $episodeOrder === 'desc' ? 'asc' : 'desc';
                    ?>
                    <button type="submit" name="order" value="<?= $otherOrder ?>" class="btn btn-sm btn-quiet"
                            aria-label="<?= esc(lang('Browse.title.orderSwitch', [$orderNames[$episodeOrder], $orderNames[$otherOrder]]), 'attr') ?>"
                            title="<?= esc(lang('Browse.title.orderSwitch', [$orderNames[$episodeOrder], $orderNames[$otherOrder]]), 'attr') ?>">
                        <span class="d-inline-flex<?= $episodeOrder === 'desc' ? ' pms-turn' : '' ?>"><?= icon('arrow-up') ?></span><?= esc($orderNames[$episodeOrder]) ?>
                    </button>
                </form>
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
        </div>
        <ul class="list-group pms-episodes pms-episodes-<?= $episodeView ?>">
            <?php foreach ($rows as $entry): ?>
                <?php
                if (isset($entry['absent'])) {
                    echo $absentRow($entry['absent']);

                    continue;
                }
                ['episode' => $episode, 'files' => $episodeFiles] = $entry['row'];
                $gone = isset($missing[(int) $episode->episodeNumber]) && ! isset($play[$episode->id]);
                $own                     = $progress[$episode->id] ?? null;
                $watched                 = $own?->state->value === 'watched';
                [$percent, $minutesLeft] = Card::position($own?->resumePositionMs() ?? 0, $own?->durationMs);
                $duration                = $episodeFiles[0]->file->durationMs ?? $episode->runtimeMs;
                $number                  = (int) $episode->episodeNumber;
                // In the reader's language, where TMDB has it.
                $episodeName     = ($translated[$episode->id]['name'] ?? null) ?? $episode->name;
                $episodeOverview = ($translated[$episode->id]['overview'] ?? null) ?? $episode->overview;
                ?>
                <?php
                // A name that only repeats the number says nothing more.
                $named = $episodeName !== '' && preg_match('/^\p{L}+\.?\s*#?0*' . $number . '$/u', trim($episodeName)) !== 1;
                $label = lang($percent === null ? 'Browse.title.playEpisode' : 'Browse.title.resumeEpisode', [$number]);
                ?>
                <li class="list-group-item pms-episode<?= $watched ? ' pms-episode-seen' : '' ?>" id="episode-<?= $episode->id ?>">
                    <div class="pms-episode-lead">
                        <?php if (isset($stills[$episode->id])): ?>
                            <?php if (isset($play[$episode->id])): ?>
                                <a class="pms-art pms-still" href="/play/<?= $play[$episode->id] ?>" aria-label="<?= esc($label, 'attr') ?>">
                                    <img src="<?= esc($stills[$episode->id], 'attr') ?>" alt="" loading="lazy" decoding="async">
                                    <span class="pms-play-mark"><?= icon('play') ?></span>
                                </a>
                            <?php else: ?>
                                <span class="pms-art pms-still"><img src="<?= esc($stills[$episode->id], 'attr') ?>" alt="" loading="lazy" decoding="async"></span>
                            <?php endif ?>
                        <?php elseif (isset($play[$episode->id])): ?>
                            <a class="btn btn-outline-primary pms-round" href="/play/<?= $play[$episode->id] ?>" aria-label="<?= esc($label, 'attr') ?>"><?= icon('play') ?></a>
                        <?php endif ?>
                    </div>
                    <div class="pms-episode-text">
                        <h3 class="h6 mb-1 text-break">
                            <?php if ($named): ?>
                                <span class="text-body-secondary" aria-hidden="true"><?= $number ?>.</span>
                                <span class="visually-hidden"><?= esc(lang('Catalog.episode', [$number])) ?>:</span>
                                <span dir="auto"><?= esc($episodeName) ?></span>
                            <?php else: ?>
                                <?= esc(lang('Catalog.episode', [$number])) ?>
                            <?php endif ?>
                        </h3>
                        <p class="d-flex flex-wrap align-items-center column-gap-3 small text-body-secondary mb-0">
                            <?php if ($gone): ?>
                                <span class="pms-tag pms-tag-warning"><?= esc(lang('Browse.title.notOnServer')) ?></span>
                            <?php endif ?>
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
                        <?php if ($episodeOverview !== null && $episodeOverview !== ''): ?>
                            <p class="small mt-1 mb-0 pms-clamp text-break" dir="auto"><?= esc($episodeOverview) ?></p>
                        <?php endif ?>
                    </div>
                    <div class="pms-episode-marks">
                        <?= view('Modules\Browse\Views\mark', [
                            'titleId' => $episode->id, 'action' => 'watched', 'value' => $watched ? '0' : '1',
                            'pressed' => $watched, 'label' => lang('Browse.watched'), 'symbol' => 'check', 'from' => null,
                            'hint'    => lang('Browse.title.episodeWatched', [$number]), 'compact' => true,
                        ], ['saveData' => false]) ?>
                        <?php if ($percent !== null && ! $watched): ?>
                            <?= view('Modules\Browse\Views\mark', [
                                'titleId' => $episode->id, 'action' => 'watched', 'value' => '0',
                                'pressed' => null, 'label' => lang('Browse.title.markUnwatched'), 'symbol' => 'close', 'from' => null,
                                'hint'    => lang('Browse.title.markEpisodeUnwatched', [$number]), 'compact' => true,
                            ], ['saveData' => false]) ?>
                        <?php endif ?>
                        <?php // The files are rarely needed: they open under the row from this button. ?>
                        <button type="button" class="btn btn-quiet pms-round collapsed" data-bs-toggle="collapse" data-bs-target="#files-<?= $episode->id ?>"
                                aria-expanded="false" aria-controls="files-<?= $episode->id ?>"
                                aria-label="<?= esc(lang('Browse.title.versionsOf', [$number]), 'attr') ?>"
                                title="<?= esc(lang('Browse.title.versions'), 'attr') ?>"><?= icon('more') ?></button>
                    </div>
                    <div class="collapse pms-episode-files small" id="files-<?= $episode->id ?>">
                        <?= view('Modules\Browse\Views\files', ['files' => $episodeFiles, 'correct' => $correct, 'playable' => $enabled], ['saveData' => false]) ?>
                    </div>
                </li>
            <?php endforeach ?>
        </ul>
    </section>

    <?= view('Modules\Browse\Views\about', compact('item', 'genres', 'directors', 'actors', 'correct', 'rescan', 'refresh') + ['extras' => $extras ?? [], 'similar' => $similar ?? [], 'lists' => $lists ?? null], ['saveData' => false]) ?>
</article>
<?= $this->endSection() ?>
