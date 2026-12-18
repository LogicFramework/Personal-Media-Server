<?php
/** Movies or shows. Variables: $title, $nav, $symbol, $filters, $choices, $view, $listing, $cards, $recent, $none. */

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\StreamFilter;

$path  = '/' . $nav;
$query = $filters->query() + ($filters->view === null ? [] : ['view' => $filters->view]) + ($select ? ['select' => '1'] : []);

// Language codes as names in the viewer's language.
$locale    = service('request')->getLocale();
$languages = static function (array $codes) use ($locale): array {
    $names = [];

    foreach ($codes as $code) {
        // mb_ucfirst() needs PHP 8.4; this project also runs on 8.3.
        $name         = (string) Locale::getDisplayLanguage($code, $locale);
        $names[$code] = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    asort($names, SORT_LOCALE_STRING);

    return $names;
};
$resolutions = [];

foreach ($choices['resolutions'] as $class) {
    $resolutions[$class] = StreamFilter::RESOLUTIONS[$class];
}

// Parameter, label key, "any" key, choices and the one made.
$streams = [
    ['resolution', 'resolution', 'anyResolution', $resolutions, $filters->streams->resolution],
    ['audio_lang', 'audio', 'anyAudio', $languages($choices['audio']), $filters->streams->audioLanguage],
    ['sub_lang', 'subtitles', 'anySubtitles', $languages($choices['subtitles']), $filters->streams->subtitleLanguage],
];
?>
<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php if ($recent !== []): ?>
    <?= view('Modules\Browse\Views\row', [
        'id'      => 'row-recent',
        'heading' => lang('Browse.list.recent'),
        'cards'   => $recent,
        'quick'   => false,
        'links'   => [$path . '?sort=added' => lang('Browse.home.newest')],
    ], ['saveData' => false]) ?>
<?php endif ?>

<h1 class="pms-section-title"><?= esc($title) ?></h1>
<form method="get" action="<?= $path ?>" data-live-search role="search">
    <div class="d-flex flex-wrap gap-2 mb-2">
        <label class="visually-hidden" for="q"><?= esc(lang('Browse.list.search')) ?></label>
        <input class="form-control pms-search" type="search" id="q" name="q" maxlength="100" autocomplete="off"
               placeholder="<?= esc(lang('Browse.list.search'), 'attr') ?>" value="<?= esc($filters->text, 'attr') ?>">
        <label class="visually-hidden" for="state"><?= esc(lang('Browse.list.state')) ?></label>
        <select class="form-select w-auto" id="state" name="state">
            <option value=""><?= esc(lang('Browse.list.anyState')) ?></option>
            <?php foreach (WatchState::cases() as $state): ?>
                <option value="<?= $state->value ?>" <?= $filters->state === $state ? 'selected' : '' ?>><?= esc(lang('Browse.' . $state->value)) ?></option>
            <?php endforeach ?>
        </select>
        <?php // First of the submit buttons, so that Enter applies the filters. ?>
        <button class="btn btn-outline-primary" type="submit"><?= icon('filter') ?><?= esc(lang('Browse.list.apply')) ?></button>
        <button class="btn btn-primary" type="submit" name="surprise" value="1"><?= icon('shuffle') ?><?= esc(lang('Browse.list.surprise')) ?></button>
    </div>
    <details class="mb-3" <?= $filters->hasExtras() ? 'open' : '' ?>>
        <summary><?= esc(lang('Browse.list.filters')) ?></summary>
        <div class="pms-panel row g-3 mx-0 mt-1">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="library"><?= esc(lang('Browse.list.library')) ?></label>
                <select class="form-select" id="library" name="library">
                    <option value=""><?= esc(lang('Browse.list.anyLibrary')) ?></option>
                    <?php foreach ($choices['libraries'] as $id => $name): ?>
                        <option value="<?= $id ?>" <?= $filters->libraryId === $id ? 'selected' : '' ?>><?= esc($name) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="genre"><?= esc(lang('Browse.list.genre')) ?></label>
                <select class="form-select" id="genre" name="genre">
                    <option value=""><?= esc(lang('Browse.list.anyGenre')) ?></option>
                    <?php foreach ($choices['genres'] as $id => $name): ?>
                        <option value="<?= $id ?>" <?= $filters->genreId === $id ? 'selected' : '' ?>><?= esc($name) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <?php if (count($choices['languages'] ?? []) > 1): ?>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="language"><?= esc(lang('Browse.list.language')) ?></label>
                    <select class="form-select" id="language" name="language">
                        <option value=""><?= esc(lang('Browse.list.anyLanguage')) ?></option>
                        <?php foreach ($choices['languages'] as $code): ?>
                            <option value="<?= esc($code, 'attr') ?>" <?= $filters->language === $code ? 'selected' : '' ?>><?= esc(mb_convert_case(Locale::getDisplayLanguage($code, service('language')->getLocale()), MB_CASE_TITLE)) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
            <?php endif ?>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="year"><?= esc(lang('Browse.list.year')) ?></label>
                <select class="form-select" id="year" name="year">
                    <option value=""><?= esc(lang('Browse.list.anyYear')) ?></option>
                    <?php foreach ($choices['years'] as $year): ?>
                        <option value="<?= $year ?>" <?= $filters->year === $year ? 'selected' : '' ?>><?= $year ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <?php foreach ($streams as [$name, $label, $any, $options, $chosen]): ?>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="<?= $name ?>"><?= esc(lang('Browse.list.' . $label)) ?></label>
                    <select class="form-select" id="<?= $name ?>" name="<?= $name ?>">
                        <option value=""><?= esc(lang('Browse.list.' . $any)) ?></option>
                        <?php foreach ($options as $value => $text): ?>
                            <option value="<?= esc((string) $value, 'attr') ?>" <?= $chosen === (string) $value ? 'selected' : '' ?>><?= esc($text) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
            <?php endforeach ?>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="sort"><?= esc(lang('Browse.list.sort')) ?></label>
                <select class="form-select" id="sort" name="sort">
                    <?php foreach (BrowseSort::cases() as $sort): ?>
                        <option value="<?= $sort->value ?>" <?= $filters->sort === $sort ? 'selected' : '' ?>><?= esc(lang('Browse.list.sorts.' . $sort->value)) ?></option>
                    <?php endforeach ?>
                </select>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="reverse" name="reverse" value="1" <?= $filters->reverse ? 'checked' : '' ?>>
                    <label class="form-check-label" for="reverse"><?= esc(lang('Browse.list.reverse')) ?></label>
                </div>
            </div>
        </div>
    </details>
    <?php if ($select): ?>
        <input type="hidden" name="select" value="1">
    <?php endif ?>
    <?php if ($filters->view !== null): ?>
        <input type="hidden" name="view" value="<?= esc($filters->view, 'attr') ?>">
    <?php endif ?>
</form>
<p class="visually-hidden" role="status" data-live-status></p>

<div id="results">
    <?php if ($none): ?>
        <p class="alert alert-info" role="alert"><?= esc(lang('Browse.list.noSurprise')) ?></p>
    <?php endif ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <span class="small text-body-secondary me-auto" data-live-count><?= esc(lang('Catalog.count', [$listing->total])) ?></span>
        <?php if (! $filters->isPlain()): ?>
            <a class="small" href="<?= esc($path . ($filters->view === null ? '' : '?view=' . $filters->view)) ?>"><?= esc(lang('Browse.list.clear')) ?></a>
        <?php endif ?>
        <?php if ($listing->total > 0): ?>
            <a class="btn btn-sm btn-quiet<?= $select ? ' active' : '' ?>"
               href="<?= esc($path . '?' . http_build_query(($select ? [] : ['select' => '1']) + $filters->query())) ?>"><?= icon('check') ?><?= esc(lang($select ? 'Browse.select.done' : 'Browse.select.start')) ?></a>
        <?php endif ?>
        <nav class="btn-group" aria-label="<?= esc(lang('Browse.list.view'), 'attr') ?>">
            <?php foreach (['grid' => 'grid', 'list' => 'rows'] as $choice => $label): ?>
                <a class="btn btn-sm btn-quiet<?= $view === $choice ? ' active' : '' ?>" <?= $view === $choice ? 'aria-current="true"' : '' ?>
                   href="<?= esc($path . '?' . http_build_query(['view' => $choice] + $filters->query())) ?>"><?= esc(lang('Browse.list.' . $label)) ?></a>
            <?php endforeach ?>
        </nav>
    </div>

    <?php if ($listing->total === 0): ?>
        <?php if ($filters->isPlain()): ?>
            <?= view('components/empty', ['symbol' => $symbol, 'heading' => $title, 'text' => lang('Catalog.empty'), 'level' => 'h2', 'setup' => true], ['saveData' => false]) ?>
        <?php else: ?>
            <p class="pms-panel text-center"><?= esc(lang('Browse.list.noResults')) ?></p>
        <?php endif ?>
    <?php elseif ($select): ?>
        <form method="post" action="<?= esc($path . '/watched?' . http_build_query($filters->query() + ['page' => $listing->page]), 'attr') ?>">
            <?= csrf_field() ?>
            <div class="pms-select-bar d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-quiet" data-select-all><?= esc(lang('Browse.select.all')) ?></button>
                <button type="submit" class="btn btn-primary" name="value" value="1"><?= icon('check') ?><?= esc(lang('Browse.select.watched')) ?></button>
                <button type="submit" class="btn btn-quiet" name="value" value="0"><?= icon('close') ?><?= esc(lang('Browse.select.unwatched')) ?></button>
            </div>
            <div class="pms-grid">
                <?php foreach ($cards as $card): ?>
                    <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => false, 'select' => true], ['saveData' => false]) ?>
                <?php endforeach ?>
            </div>
        </form>
    <?php elseif ($view === 'list'): ?>
        <?= view('Modules\Browse\Views\rows', ['cards' => $cards], ['saveData' => false]) ?>
    <?php else: ?>
        <div class="pms-grid">
            <?php foreach ($cards as $card): ?>
                <?= view('Modules\Browse\Views\card', ['card' => $card, 'quick' => false, 'select' => false], ['saveData' => false]) ?>
            <?php endforeach ?>
        </div>
    <?php endif ?>

    <?= view('Modules\Browse\Views\pager', ['page' => $listing->page, 'pages' => $listing->pages, 'path' => $path, 'query' => $query], ['saveData' => false]) ?>
</div>
<?= $this->endSection() ?>
