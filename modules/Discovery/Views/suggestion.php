<?php
/** One suggestion. Variables: $item (SuggestionPages::discover()), $from. */
$record = $item['record'];
$meta   = array_filter([
    lang('Discovery.' . $item['kind']),
    $item['year'] === null ? null : (string) $item['year'],
    $item['genres'] === [] ? null : implode(', ', $item['genres']),
]);
?>
<article class="pms-panel pms-suggestion" id="s-<?= esc($item['kind'], 'attr') ?>-<?= (int) $item['tmdbId'] ?>" data-suggestion>
    <div class="d-flex gap-3">
        <span class="pms-art pms-suggestion-art pms-art-<?= art_tone($item['name']) ?>">
            <?php if ($item['poster'] !== null): ?>
                <img src="<?= esc($item['poster'], 'attr') ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
                <span class="pms-art-name" aria-hidden="true" dir="auto"><?= esc($item['name']) ?></span>
            <?php endif ?>
        </span>
        <div class="flex-grow-1 min-w-0">
            <h3 class="h5 mb-1 text-break" dir="auto"><?= esc($item['name']) ?></h3>
            <p class="small text-body-secondary mb-1"><?= esc(implode(' · ', $meta)) ?></p>
            <?php if ($record->rating !== null): ?>
                <p class="small mb-1"><?= esc(lang('Discovery.rating', [$record->rating])) ?> · <span class="text-body-secondary"><?= esc(lang('Discovery.votes', [(int) $record->votes])) ?></span></p>
            <?php endif ?>
            <ul class="list-unstyled small mb-2">
                <?php foreach ($item['because'] as $reason): ?>
                    <li dir="auto"><?= esc($reason) ?></li>
                <?php endforeach ?>
            </ul>
            <?php if ($record->overview !== null): ?>
                <p class="small pms-suggestion-overview text-break" dir="auto"><?= esc($record->overview) ?></p>
            <?php endif ?>
            <details class="small mb-2">
                <summary><?= esc(lang('Discovery.parts.label')) ?></summary>
                <dl class="pms-suggestion-parts mb-0">
                    <?php foreach (['S', 'P', 'G', 'Q'] as $part): ?>
                        <?php $value = max(0.0, (float) ($item['parts'][$part] ?? 0)) ?>
                        <dt><?= esc(lang('Discovery.parts.' . $part)) ?></dt>
                        <dd><progress class="pms-progress pms-progress-line pms-suggestion-bar" max="100" value="<?= round($value * 100) ?>" aria-hidden="true"></progress> <?= round($value * 100) ?>%</dd>
                    <?php endforeach ?>
                </dl>
            </details>
            <p class="d-flex flex-wrap gap-2 mb-2">
                <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer" href="<?= esc($item['tmdb']) ?>"><?= esc(lang('Discovery.tmdb')) ?></a>
                <?php if ($item['imdb'] !== null): ?>
                    <a class="btn btn-sm btn-quiet" target="_blank" rel="noopener noreferrer" href="<?= esc($item['imdb']) ?>"><?= esc(lang('Discovery.imdb')) ?></a>
                <?php endif ?>
            </p>
            <?= view('Modules\Discovery\Views\buttons', ['kind' => $item['kind'], 'tmdbId' => $item['tmdbId'], 'name' => $item['name'], 'actions' => ['want', 'liked', 'disliked', 'hide'], 'from' => $from], ['saveData' => false]) ?>
        </div>
    </div>
</article>
