<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?php
$isNew    = $profile === null;
$name     = session('old_name') ?? $profile?->name ?? '';
$selected = session('old_avatar') ?? $profile?->avatar ?? $avatars[0];
$locked   = $profile?->hasPin() ?? false;
$language = session('old_locale') ?: ($profile?->locale ?? service('request')->getLocale());
$old              = session('old_preferences') ?? [];
$audioLanguage    = $old['preferred_audio_lang'] ?? $profile?->preferredAudioLang ?? '';
$subtitleLanguage = $old['preferred_subtitle_lang'] ?? $profile?->preferredSubtitleLang ?? '';
$subtitleMode     = $old['subtitle_mode'] ?? $profile?->subtitleMode ?? 'off';
$viewMode         = $old['view_mode'] ?? $profile?->viewMode ?? 'grid';
$autoplay         = isset($old['autoplay_next']) ? $old['autoplay_next'] === '1' : ($profile?->autoplayNext ?? true);
$languageName     = static fn (string $code): string => \Locale::getDisplayName($code, service('request')->getLocale()) ?: $code;
?>
<div class="pms-narrow pms-panel">
    <h1 class="h3 mb-3"><?= esc(lang($isNew ? 'Identity.profiles.add' : 'Identity.profiles.edit')) ?></h1>
    <form method="post" action="<?= $isNew ? '/profiles' : '/profiles/' . $profile->id ?>">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="name"><?= esc(lang('Identity.profiles.name')) ?></label>
            <input class="form-control" id="name" name="name" type="text" maxlength="30" required dir="auto"
                   autocomplete="off" value="<?= esc((string) $name, 'attr') ?>">
        </div>
        <fieldset class="mb-3">
            <legend class="form-label fs-6"><?= esc(lang('Identity.profiles.avatar')) ?></legend>
            <div class="d-flex flex-wrap gap-2 pms-avatar-choice">
                <?php foreach ($avatars as $avatar): ?>
                    <input class="btn-check" type="radio" name="avatar" id="avatar-<?= esc($avatar, 'attr') ?>"
                           value="<?= esc($avatar, 'attr') ?>" <?= $selected === $avatar ? 'checked' : '' ?> required>
                    <label class="btn btn-outline-primary" for="avatar-<?= esc($avatar, 'attr') ?>">
                        <img src="/assets/avatars/<?= esc($avatar, 'attr') ?>.svg" alt="<?= esc(lang('Identity.profiles.avatars.' . $avatar), 'attr') ?>">
                    </label>
                <?php endforeach ?>
            </div>
        </fieldset>
        <div class="mb-3">
            <label class="form-label" for="locale"><?= esc(lang('Identity.profiles.language')) ?></label>
            <select class="form-select" id="locale" name="locale">
                <?php foreach ($locales as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>" <?= $language === $code ? 'selected' : '' ?>><?= esc(lang('Identity.profiles.locales.' . $code)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="preferred_audio_lang"><?= esc(lang('Identity.profiles.audioLanguage')) ?></label>
            <select class="form-select" id="preferred_audio_lang" name="preferred_audio_lang">
                <option value=""><?= esc(lang('Identity.profiles.noAudioLanguage')) ?></option>
                <?php foreach ($subtitleLanguages as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>" <?= $audioLanguage === $code ? 'selected' : '' ?>><?= esc($languageName($code)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="preferred_subtitle_lang"><?= esc(lang('Identity.profiles.subtitleLanguage')) ?></label>
            <select class="form-select" id="preferred_subtitle_lang" name="preferred_subtitle_lang" aria-describedby="subtitle-language-help">
                <option value=""><?= esc(lang('Identity.profiles.noSubtitleLanguage')) ?></option>
                <?php foreach ($subtitleLanguages as $code): ?>
                    <option value="<?= esc($code, 'attr') ?>" lang="<?= esc($code, 'attr') ?>" <?= $subtitleLanguage === $code ? 'selected' : '' ?>><?= esc($languageName($code)) ?></option>
                <?php endforeach ?>
            </select>
            <div class="form-text" id="subtitle-language-help"><?= esc(lang('Identity.profiles.subtitleLanguageHelp')) ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="subtitle_mode"><?= esc(lang('Identity.profiles.subtitleMode')) ?></label>
            <select class="form-select" id="subtitle_mode" name="subtitle_mode">
                <?php foreach ($subtitleModes as $mode): ?>
                    <option value="<?= esc($mode, 'attr') ?>" <?= $subtitleMode === $mode ? 'selected' : '' ?>><?= esc(lang('Identity.profiles.subtitleModes.' . $mode)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="view_mode"><?= esc(lang('Identity.profiles.viewMode')) ?></label>
            <select class="form-select" id="view_mode" name="view_mode">
                <?php foreach ($viewModes as $mode): ?>
                    <option value="<?= esc($mode, 'attr') ?>" <?= $viewMode === $mode ? 'selected' : '' ?>><?= esc(lang('Identity.profiles.viewModes.' . $mode)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="form-check mb-3">
            <input type="hidden" name="autoplay_next" value="0">
            <input class="form-check-input" type="checkbox" id="autoplay_next" name="autoplay_next" value="1" <?= $autoplay ? 'checked' : '' ?>>
            <label class="form-check-label" for="autoplay_next"><?= esc(lang('Identity.profiles.autoplayNext')) ?></label>
        </div>
        <div class="mb-3">
            <label class="form-label" for="pin"><?= esc(lang($locked ? 'Identity.profiles.newPin' : 'Identity.profiles.pin')) ?></label>
            <input class="form-control" id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]{4,8}"
                   maxlength="8" autocomplete="new-password" aria-describedby="pin-help">
            <div class="form-text" id="pin-help">
                <?= esc(lang('Identity.profiles.pinHelp')) ?>
                <?= $locked ? esc(lang('Identity.profiles.keepPinHelp')) : '' ?>
            </div>
        </div>
        <?php if ($locked): ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="remove_pin" name="remove_pin" value="1">
                <label class="form-check-label" for="remove_pin"><?= esc(lang('Identity.profiles.removePin')) ?></label>
            </div>
            <?= view('Modules\Identity\Views\profiles\proof', ['prefix' => 'save'], ['saveData' => false]) ?>
        <?php endif ?>
        <button class="btn btn-primary" type="submit"><?= esc(lang($isNew ? 'Identity.profiles.create' : 'Identity.profiles.save')) ?></button>
        <a class="btn btn-link" href="/profiles"><?= esc(lang('Identity.profiles.cancel')) ?></a>
    </form>

    <?php if (! $isNew): ?>
        <hr class="my-4">
        <details>
            <summary class="text-danger"><?= esc(lang('Identity.profiles.delete')) ?></summary>
            <form method="post" action="/profiles/<?= $profile->id ?>/delete" class="mt-3">
                <?= csrf_field() ?>
                <p><?= esc(lang('Identity.profiles.deleteWarning')) ?></p>
                <?php if ($locked): ?>
                    <?= view('Modules\Identity\Views\profiles\proof', ['prefix' => 'delete'], ['saveData' => false]) ?>
                <?php endif ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="confirm-delete" required>
                    <label class="form-check-label" for="confirm-delete"><?= esc(lang('Identity.profiles.deleteConfirm')) ?></label>
                </div>
                <button class="btn btn-danger" type="submit"><?= esc(lang('Identity.profiles.delete')) ?></button>
            </form>
        </details>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
