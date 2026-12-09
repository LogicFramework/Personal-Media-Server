<?php /** An episode of a source, played by the source's own player. Variables: $seriesId, $name, $code, $season, $episode, $url, $canGet, $task. */ ?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<a class="pms-back" href="/following/<?= (int) $seriesId ?>"><span class="pms-flip d-inline-flex"><?= icon('arrow-start') ?></span><?= esc($name) ?></a>
<h1 class="h3 text-break" dir="auto"><?= esc($name) ?> <small class="text-body-secondary"><?= esc($code) ?></small></h1>

<div class="ratio ratio-16x9 mb-3">
    <iframe src="<?= esc($url, 'attr') ?>" title="<?= esc($name . ' ' . $code, 'attr') ?>"
            sandbox="allow-scripts allow-same-origin allow-presentation allow-forms"
            allow="fullscreen" allowfullscreen referrerpolicy="no-referrer" loading="lazy"></iframe>
</div>
<p class="small text-body-secondary">
    <?= esc(lang('Sources.following.watchHint')) ?>
    <a href="<?= esc($url, 'attr') ?>" target="_blank" rel="noopener noreferrer"><?= esc(lang('Sources.following.openOnSite')) ?></a>
</p>
<?php if ($canGet): ?>
    <section class="pms-panel">
        <h2 class="h5"><?= esc(lang('Sources.following.downloadTitle')) ?></h2>
        <p class="small text-body-secondary"><?= esc(lang('Sources.following.downloadHelp')) ?></p>
        <?php if ($task !== null): ?>
            <p class="small"><?= esc(lang('Sources.taskStatus.' . $task['status'])) ?><?= $task['error'] === null ? '' : ' (' . esc($task['error']) . ')' ?></p>
        <?php endif ?>
        <?php if ($task === null || $task['status'] !== 'completed'): ?>
            <form method="post" action="/following/<?= (int) $seriesId ?>/download/<?= (int) $season ?>/<?= (int) $episode ?>" class="input-group">
                <?= csrf_field() ?>
                <input class="form-control" name="url" type="url" maxlength="2000" required dir="ltr" placeholder="https://" aria-label="<?= esc(lang('Sources.following.downloadTitle'), 'attr') ?>">
                <button class="btn btn-primary" type="submit"><?= esc(lang('Sources.following.downloadButton')) ?></button>
            </form>
        <?php endif ?>
    </section>
<?php endif ?>
<?= $this->endSection() ?>
