<?php
/**
 * One credited person. Variables: $person (TitleFacts::person() without its credits), $cards,
 * $roles (the characters played, by title id), $jobs, $pending (the record was just asked for),
 * $elsewhere (the other movies and shows TMDB credits them in, grouped; null until TMDB was asked)
 * $links (their pages on TMDB and IMDb), $tmdbId and $taste (the profile's like or dislike, or null).
 */
$lived = array_filter([
    $person['birthday'] === null ? '' : lang('Browse.person.born', [$person['birthday']]),
    $person['deathday'] === null ? '' : lang('Browse.person.died', [$person['deathday']]),
    (string) $person['placeOfBirth'],
], static fn (string $fact): bool => $fact !== '');
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<article class="pms-detail" data-person>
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
                <p class="d-flex flex-wrap gap-2 mt-2 mb-0">
                    <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer" href="<?= esc($links['tmdb']) ?>"><?= esc(lang('Browse.person.tmdb')) ?></a>
                    <?php if ($links['imdb'] !== null): ?>
                        <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer" href="<?= esc($links['imdb']) ?>"><?= esc(lang('Browse.title.imdb')) ?></a>
                    <?php endif ?>
                </p>
                <div class="mt-2">
                    <?= view('Modules\Browse\Views\taste-buttons', ['action' => '/people/' . $person['id'] . '/taste', 'mark' => $taste], ['saveData' => false]) ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($person['biography'] !== null): ?>
        <h2 class="pms-section-title"><?= esc(lang('Browse.person.biography')) ?></h2>
        <p class="text-break" dir="auto"><?= nl2br(esc($person['biography'])) ?></p>
    <?php endif ?>
    <?php if ($pending): ?>
        <?php /* person-loading.js asks for the page again until TMDB's answer is there, and shows it in place. */ ?>
        <div class="d-flex align-items-center gap-2 text-body-secondary mb-3" role="status" data-person-loading
             data-label-slow="<?= esc(lang('Browse.person.pendingSlow'), 'attr') ?>">
            <span class="spinner-border spinner-border-sm flex-shrink-0" aria-hidden="true" data-person-spinner></span>
            <span data-person-loading-text><?= esc(lang('Browse.person.pending')) ?></span>
        </div>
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

    <?php /* What else TMDB credits them in. Only a title that is on this server leads somewhere. */ ?>
    <?php foreach ($elsewhere ?? [] as $index => $group): ?>
        <section aria-labelledby="person-elsewhere-<?= $index ?>">
            <h2 class="pms-section-title" id="person-elsewhere-<?= $index ?>"><?= esc(lang("Browse.person.elsewhere.{$group['role']}.{$group['kind']}", [count($group['entries'])])) ?></h2>
            <div class="pms-grid">
                <?php foreach ($group['entries'] as $entry): ?>
                    <?php $meta = array_filter([(string) $entry['year'], $entry['episodes'] === null ? '' : lang('Browse.person.episodes', [$entry['episodes']])], static fn (string $part): bool => $part !== '') ?>
                    <div>
                        <<?= $entry['url'] === null ? 'div' : 'a href="' . esc($entry['url']) . '"' ?> class="pms-card<?= $entry['url'] === null ? ' pms-card-still' : '' ?>">
                            <span class="pms-art pms-art-<?= art_tone($entry['name']) ?>">
                                <?php if ($entry['poster'] !== null): ?>
                                    <img src="<?= esc($entry['poster'], 'attr') ?>" alt="" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <span class="pms-art-name" aria-hidden="true" dir="auto"><?= esc($entry['name']) ?></span>
                                <?php endif ?>
                                <?php if ($entry['url'] !== null): ?>
                                    <span class="pms-badge"><?= esc(lang('Browse.person.here')) ?></span>
                                <?php endif ?>
                            </span>
                            <span class="pms-card-title" dir="auto"><?= esc($entry['name']) ?></span>
                            <span class="pms-card-meta"><?= esc(implode(' · ', $meta)) ?></span>
                        </<?= $entry['url'] === null ? 'div' : 'a' ?>>
                        <?php if ($entry['character'] !== null): ?>
                            <p class="small text-body-secondary text-break mb-0" dir="auto"><?= esc($entry['character']) ?></p>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
    <?php endforeach ?>
    <?php if (($elsewhere ?? []) !== []): ?>
        <p class="small text-body-secondary mt-3 mb-0"><?= esc(lang('Browse.person.source')) ?></p>
    <?php endif ?>
</article>
<?= $this->endSection() ?>
