<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('Modules\\Admin\\Views\\nav', ['section' => $section], ['saveData' => false]) ?>
<h1 class="h3"><?= esc(lang('Admin.episodes.title')) ?></h1>
<p class="text-body-secondary"><?= esc(lang('Admin.episodes.help')) ?></p>
<?php
$code = static fn (int $season, int $episode): string => sprintf('S%02dE%02d', $season, $episode);
?>
<section class="pms-panel">
    <?php if ($shows === []): ?><p class="text-body-secondary mb-0"><?= esc(lang('Admin.episodes.none')) ?></p><?php endif ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($shows as $show): ?>
            <li class="list-group-item px-0">
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <a class="me-auto fw-semibold text-break" href="/titles/<?= (int) $show->showId ?>" dir="auto"><?= esc($show->name . ($show->year !== null ? ' (' . $show->year . ')' : '')) ?></a>
                    <span class="pms-tag pms-tag-warning"><?= esc(lang('Admin.episodes.count', [count($show->missing)])) ?></span>
                </div>
                <ul class="small mb-1 mt-1 ps-3">
                    <?php foreach ($show->missing as $episode): ?>
                        <li>
                            <span dir="ltr"><?= esc($code($episode->season, $episode->episode)) ?></span>
                            <span dir="auto"><?= esc($episode->name) ?></span>
                            <span class="text-body-secondary" dir="ltr">· <?= esc($episode->airDate ?? '') ?></span>
                        </li>
                    <?php endforeach ?>
                </ul>
                <?php if ($show->next !== null): ?>
                    <div class="small text-body-secondary">
                        <?= esc(lang('Admin.episodes.next', [$code($show->next->season, $show->next->episode), (string) $show->next->airDate])) ?>
                    </div>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
</section>
<p class="small text-body-secondary"><?= esc(lang('Admin.episodes.note')) ?></p>
<?= $this->endSection() ?>
