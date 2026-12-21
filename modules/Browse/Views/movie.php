<?php
/** One movie. Variables: those of TitlePages::movie(), $nav and $correct. */

use Modules\Browse\Services\Card;

$playable                = $enabled && $state['media_file_id'] !== null;
$resumes                 = $state['position_ms'] > 0;
[$percent, $minutesLeft] = Card::position($state['position_ms'], $state['duration_ms']);
$watched                 = $state['state'] === 'watched';
$mark                    = ['titleId' => $item->id, 'from' => null, 'hint' => null];
?>
<?= $this->extend('layouts/main') ?>

<?php if (($poster ?? $backdrop ?? null) !== null): ?>
    <?= $this->section('ambient') ?><img src="<?= esc($poster ?? $backdrop, 'attr') ?>" alt="" decoding="async"><?= $this->endSection() ?>
<?php endif ?>

<?= $this->section('content') ?>
<article class="pms-detail">
    <?= view('Modules\Browse\Views\heading', [
        'item'     => $item,
        'nav'      => $nav,
        'poster'   => $poster,
        'backdrop' => $backdrop,
        'logo'     => $logo ?? null,
        'extras'   => $extras ?? [],
        'facts'    => [
            $durationMs === null ? '' : lang('Catalog.minutes', [max(1, (int) round($durationMs / 60000))]),
            (string) $resolution,
        ],
    ], ['saveData' => false]) ?>

    <?php if ($collection !== null): ?>
        <p class="mb-3"><a class="d-inline-flex align-items-center gap-1" href="/collections/<?= $collection->id ?>"><?= icon('collection') ?><?= esc(lang('Browse.collection.partOf', [$collection->name])) ?></a></p>
    <?php endif ?>

    <div id="actions" class="mb-3">
        <div class="pms-cta">
            <?php if ($playable): ?>
                <a class="btn btn-primary btn-lg" href="/play/<?= $state['media_file_id'] ?>">
                    <?= icon('play') ?><?= esc(lang($resumes ? 'Browse.resume' : ($watched ? 'Browse.again' : 'Browse.play'))) ?>
                </a>
            <?php endif ?>
            <?= view('Modules\Browse\Views\mark', $mark + [
                'action' => 'watched', 'value' => $watched ? '0' : '1', 'pressed' => $watched,
                'label'  => lang('Browse.watched'), 'symbol' => 'check',
            ], ['saveData' => false]) ?>
            <?php if ($state['state'] === 'partial'): ?>
                <?= view('Modules\Browse\Views\mark', $mark + [
                    'action' => 'watched', 'value' => '0', 'pressed' => null,
                    'label'  => lang('Browse.title.markUnwatched'), 'symbol' => 'close',
                ], ['saveData' => false]) ?>
            <?php endif ?>
            <?php if ($taste['offered']): ?>
                <?= view('Modules\Browse\Views\taste-buttons', ['action' => '/titles/' . $item->id . '/taste', 'mark' => $taste['mark']], ['saveData' => false]) ?>
            <?php endif ?>
        </div>
        <?php if (! $playable): ?>
            <p class="alert alert-secondary mt-2 mb-0"><?= esc(lang($enabled ? 'Browse.title.notPlayable' : 'Browse.title.disabled')) ?></p>
        <?php endif ?>
        <?php if ($percent !== null): ?>
            <div class="pms-watched mt-3">
                <progress class="pms-progress pms-progress-line" max="100" value="<?= $percent ?>" aria-hidden="true"></progress>
                <p class="small text-body-secondary mb-0"><?= esc(lang('Browse.partial') . ' · ' . lang('Browse.minutesLeft', [$minutesLeft])) ?></p>
            </div>
        <?php endif ?>
    </div>

    <?= view('Modules\Browse\Views\about', compact('item', 'genres', 'directors', 'actors', 'correct', 'rescan', 'refresh') + ['extras' => $extras ?? [], 'similar' => $similar ?? [], 'lists' => $lists ?? null], ['saveData' => false]) ?>

    <section class="pms-panel mt-3">
        <h2 class="h5"><?= esc(lang('Browse.title.versions')) ?></h2>
        <?= view('Modules\Browse\Views\files', ['files' => $files, 'correct' => $correct, 'playable' => $enabled, 'autoSubtitles' => true], ['saveData' => false]) ?>
    </section>
</article>
<?= $this->endSection() ?>
