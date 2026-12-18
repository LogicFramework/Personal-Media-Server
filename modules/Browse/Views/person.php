<?php
/**
 * One credited person. Variables: $person (TitleFacts::person() without its credits), $cards,
 * $roles (the characters played, by title id), $jobs and $pending (the record was just asked for).
 */
$lived = array_filter([
    $person['birthday'] === null ? '' : lang('Browse.person.born', [$person['birthday']]),
    $person['deathday'] === null ? '' : lang('Browse.person.died', [$person['deathday']]),
    (string) $person['placeOfBirth'],
], static fn (string $fact): bool => $fact !== '');
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<article class="pms-detail">
    <div class="pms-heading">
        <div class="pms-heading-row">
            <?php if ($person['photo'] !== null): ?>
                <span class="pms-art pms-poster pms-poster-page"><img src="<?= esc($person['photo'], 'attr') ?>" alt=""></span>
            <?php endif ?>
            <div class="pms-heading-text">
                <h1 class="h3 mb-1 text-break" dir="auto"><?= esc($person['name']) ?></h1>
                <?php if ($jobs !== []): ?>
                    <p class="text-body-secondary mb-1"><?= esc(implode(' · ', array_map(static fn (string $job): string => lang('Browse.person.jobs.' . $job), $jobs))) ?></p>
                <?php endif ?>
                <?php if ($lived !== []): ?>
                    <p class="text-body-secondary mb-0" dir="auto"><?= esc(implode(' · ', $lived)) ?></p>
                <?php endif ?>
            </div>
        </div>
    </div>

    <?php if ($person['biography'] !== null): ?>
        <h2 class="pms-section-title"><?= esc(lang('Browse.person.biography')) ?></h2>
        <p class="text-break" dir="auto"><?= nl2br(esc($person['biography'])) ?></p>
    <?php elseif ($pending): ?>
        <p class="text-body-secondary"><?= esc(lang('Browse.person.pending')) ?></p>
    <?php endif ?>

    <section aria-labelledby="person-titles">
        <h2 class="pms-section-title" id="person-titles"><?= esc(lang('Browse.person.titles', [count($cards)])) ?></h2>
        <div class="pms-grid">
            <?php foreach ($cards as $card): ?>
                <div>
                    <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => false], ['saveData' => false]) ?>
                    <?php if (isset($roles[$card->id])): ?>
                        <p class="small text-body-secondary text-break mb-0" dir="auto"><?= esc($roles[$card->id]) ?></p>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
        </div>
    </section>
</article>
<?= $this->endSection() ?>
