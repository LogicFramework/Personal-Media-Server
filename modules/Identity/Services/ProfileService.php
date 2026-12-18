<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Config\App;
use Modules\Identity\Config\Identity;
use Modules\Identity\Models\ProfileModel;

/**
 * The one personal identity of an account (contract revision 2): display name, avatar and
 * preferences. There is no creation, selection, deletion or PIN: the row is made with the
 * account (or, for an older account, the first time it is needed) and a unique index keeps it single.
 */
class ProfileService
{
    public const NAME_MAX_LENGTH = 30;

    /** The values of profiles.subtitle_mode and profiles.view_mode, the default first. */
    public const SUBTITLE_MODES = ['off', 'forced', 'always'];

    public const VIEW_MODES = ['grid', 'list'];

    /** The values of profiles.episode_view and profiles.episode_order, the default first. */
    public const EPISODE_VIEWS = ['list', 'grid'];

    public const EPISODE_ORDERS = ['desc', 'asc'];

    public function __construct(
        private readonly ProfileModel $profiles,
        private readonly Identity $config,
    ) {
    }

    /**
     * The account's identity; made on first use, without a race (INSERT OR IGNORE on the unique index).
     */
    public function identity(User $account): Profile
    {
        $row = $this->profiles->forAccount((int) $account->id)[0] ?? null;

        if ($row === null) {
            $name = mb_substr(trim((string) $account->username), 0, self::NAME_MAX_LENGTH);
            $this->profiles->connection()->query(
                'INSERT OR IGNORE INTO profiles (user_id, name, avatar, locale) VALUES (?, ?, ?, ?)',
                [(int) $account->id, $name === '' ? 'member' : $name, 'fox', config(App::class)->defaultLocale],
            );
            $row = $this->profiles->forAccount((int) $account->id)[0];
        }

        return Profile::fromRow($row);
    }

    /**
     * @throws IdentityException when the id is not the identity of this account
     */
    public function get(User $account, int $id): Profile
    {
        $profile = $this->identity($account);

        return $profile->id === $id ? $profile : throw IdentityException::profileNotFound();
    }

    /**
     * Changes the given fields only.
     *
     * @param array<string, mixed> $input any of display_name (or name), avatar, locale and the preferences
     *
     * @throws IdentityException
     */
    public function update(User $account, array $input): Profile
    {
        $current = $this->identity($account);
        $errors  = [];
        $changes = [];

        $name = $input['display_name'] ?? $input['name'] ?? null;

        if (array_key_exists('display_name', $input) || array_key_exists('name', $input)) {
            $changes['name'] = $this->checkName($name, $errors);
        }

        if (array_key_exists('avatar', $input)) {
            $changes['avatar'] = $this->checkAvatar($input['avatar'], $errors);
        }

        if (array_key_exists('locale', $input)) {
            $changes['locale'] = $this->checkLocale($input['locale'], $errors);
        }

        $changes += $this->preferences($input, $errors);

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        if ($changes !== []) {
            $changes['updated_at'] = gmdate('Y-m-d H:i:s', Time::now()->getTimestamp()) . '+00';
            $this->profiles->update($current->id, $changes);
        }

        return $this->identity($account);
    }

    /** @param array<string, string> $errors */
    private function checkName(mixed $name, array &$errors): string
    {
        $name = is_string($name) ? trim($name) : '';

        if (
            $name === ''
            || ! mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name) > self::NAME_MAX_LENGTH
            || preg_match('/\p{Cc}/u', $name) === 1
        ) {
            $errors['display_name'] = lang('Identity.error.profileName', [self::NAME_MAX_LENGTH]);
        }

        return $name;
    }

    /** @param array<string, string> $errors */
    private function checkAvatar(mixed $avatar, array &$errors): string
    {
        if (! in_array($avatar, $this->config->avatars, true)) {
            $errors['avatar'] = lang('Identity.error.avatar');

            return '';
        }

        return $avatar;
    }

    /** @param array<string, string> $errors */
    private function checkLocale(mixed $locale, array &$errors): string
    {
        if (! in_array($locale, config(App::class)->supportedLocales, true)) {
            $errors['locale'] = lang('Identity.error.locale');

            return '';
        }

        return $locale;
    }

    /**
     * The preferences among the input, checked and as stored: preferred_audio_lang,
     * preferred_subtitle_lang, subtitle_mode, view_mode, episode_view, episode_order, night_audio and autoplay_next.
     *
     * @param array<string, mixed>               $input
     * @param array<string, list<string>|string> $errors
     *
     * @return array<string, mixed> Only the fields that were given.
     */
    private function preferences(array $input, array &$errors): array
    {
        $changes = [];

        foreach (['preferred_audio_lang' => 'audioLanguage', 'preferred_subtitle_lang' => 'subtitleLanguage'] as $field => $message) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $language        = $input[$field] === '' ? null : $input[$field];
            $changes[$field] = $language;

            if ($language !== null && ! in_array($language, $this->config->subtitleLanguages, true)) {
                $errors[$field] = lang('Identity.error.' . $message);
            }
        }

        $choices = [
            'subtitle_mode' => [self::SUBTITLE_MODES, 'subtitleMode'],
            'view_mode'     => [self::VIEW_MODES, 'viewMode'],
            'episode_view'  => [self::EPISODE_VIEWS, 'episodeView'],
            'episode_order' => [self::EPISODE_ORDERS, 'episodeOrder'],
        ];

        foreach ($choices as $field => [$allowed, $message]) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $changes[$field] = $input[$field];

            if (! in_array($input[$field], $allowed, true)) {
                $errors[$field] = lang('Identity.error.' . $message);
            }
        }

        if (array_key_exists('night_audio', $input)) {
            if (! is_bool($input['night_audio'])) {
                $errors['night_audio'] = lang('Identity.error.nightAudio');
            }

            $changes['night_audio'] = (int) ($input['night_audio'] === true);
        }

        if (array_key_exists('autoplay_next', $input)) {
            $autoplay = $input['autoplay_next'];

            if (! in_array($autoplay, [true, false, 1, 0, '1', '0'], true)) {
                $errors['autoplay_next'] = lang('Identity.error.autoplayNext');
            }

            $changes['autoplay_next'] = (int) in_array($autoplay, [true, 1, '1'], true);
        }

        return $changes;
    }
}
