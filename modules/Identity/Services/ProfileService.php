<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Config\App;
use Modules\Identity\Config\Identity;
use Modules\Identity\Models\ProfileModel;
use SensitiveParameter;

/**
 * Profiles of one account, their PINs and lockout (PRO-01, PRO-02).
 */
class ProfileService
{
    public const NAME_MAX_LENGTH = 30;

    /** The values of profiles.subtitle_mode and profiles.view_mode, the default first. */
    public const SUBTITLE_MODES = ['off', 'forced', 'always'];

    public const VIEW_MODES = ['grid', 'list'];

    public function __construct(
        private readonly ProfileModel $profiles,
        private readonly SignInService $signIn,
        private readonly AuditLog $audit,
        private readonly Identity $config,
    ) {
    }

    /**
     * @return list<Profile>
     */
    public function list(User $account): array
    {
        return array_map(Profile::fromRow(...), $this->profiles->forAccount((int) $account->id));
    }

    /**
     * @throws IdentityException when the account owns no such profile
     */
    public function get(User $account, int $id): Profile
    {
        return Profile::fromRow(
            $this->profiles->findOwned((int) $account->id, $id) ?? throw IdentityException::profileNotFound(),
        );
    }

    /**
     * @param array<string, mixed> $input name, avatar and optionally pin, locale and the
     *                                    preferences (see preferences())
     *
     * @throws IdentityException
     */
    public function create(User $account, #[SensitiveParameter] array $input): Profile
    {
        $errors = [];
        $name   = $this->checkName($account, $input['name'] ?? null, null, $errors);
        $avatar = $this->checkAvatar($input['avatar'] ?? null, $errors);
        $pin    = $this->checkPin($input['pin'] ?? null, $errors);
        $locale = $this->checkLocale($input['locale'] ?? config(App::class)->defaultLocale, $errors);
        $prefs  = $this->preferences($input, $errors);

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        $id = $this->profiles->insert([
            'user_id'  => (int) $account->id,
            'name'     => $name,
            'avatar'   => $avatar,
            'locale'   => $locale,
            'pin_hash' => $pin === '' ? null : $this->hashPin($pin),
        ] + $prefs, true);

        return $this->get($account, (int) $id);
    }

    /**
     * Changes the given fields only. A "pin" of null or "" removes the PIN.
     * A protected profile needs its PIN or the account password.
     *
     * @param array<string, mixed> $input any of name, avatar, locale, pin and the preferences
     *
     * @throws IdentityException
     */
    public function update(User $account, int $id, #[SensitiveParameter] array $input, Proof $proof): Profile
    {
        $this->authorize($account, $id, $proof);

        $errors  = [];
        $changes = [];

        if (array_key_exists('name', $input)) {
            $changes['name'] = $this->checkName($account, $input['name'], $id, $errors);
        }

        if (array_key_exists('avatar', $input)) {
            $changes['avatar'] = $this->checkAvatar($input['avatar'], $errors);
        }

        if (array_key_exists('locale', $input)) {
            $changes['locale'] = $this->checkLocale($input['locale'], $errors);
        }

        $changes += $this->preferences($input, $errors);

        if (array_key_exists('pin', $input)) {
            $pin = $this->checkPin($input['pin'], $errors);

            $changes += [
                'pin_hash'            => $pin === '' ? null : $this->hashPin($pin),
                'pin_failed_attempts' => 0,
                'pin_lockouts'        => 0,
                'pin_locked_until'    => null,
            ];
        }

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        if ($changes !== []) {
            $changes['updated_at'] = $this->timestamp(Time::now()->getTimestamp());
            $this->profiles->update($id, $changes);
        }

        return $this->get($account, $id);
    }

    /**
     * Deletes the profile and, by cascade, its viewing data.
     *
     * @throws IdentityException
     */
    public function delete(User $account, int $id, Proof $proof): void
    {
        $this->authorize($account, $id, $proof);
        $this->profiles->delete($id);
    }

    /**
     * An administrator removes a forgotten PIN; no PIN or password of the
     * account is needed. Callers check that the one acting is an administrator.
     *
     * @throws IdentityException
     */
    public function removePinAsAdmin(int $actorId, User $account, int $id, ?string $address = null): void
    {
        $this->get($account, $id);
        $this->resetLock($id);
        $this->profiles->update($id, ['pin_hash' => null, 'updated_at' => $this->timestamp(Time::now()->getTimestamp())]);
        $this->audit->record('profile.pin_removed', $actorId, $id, $address, ['account' => (int) $account->id]);
    }

    /**
     * An administrator deletes a profile and its viewing data.
     *
     * @throws IdentityException
     */
    public function deleteAsAdmin(int $actorId, User $account, int $id, ?string $address = null): void
    {
        $name = $this->get($account, $id)->name;
        $this->profiles->delete($id);
        $this->audit->record('profile.deleted', $actorId, address: $address, context: ['account' => (int) $account->id, 'profile' => $name]);
    }

    /**
     * An administrator creates a profile of an account, without a PIN. Callers
     * check that the one acting is an administrator.
     *
     * @throws IdentityException
     */
    public function createAsAdmin(int $actorId, User $account, string $name, string $avatar, string $locale, ?string $address = null): Profile
    {
        $profile = $this->create($account, ['name' => $name, 'avatar' => $avatar, 'locale' => $locale]);
        $this->audit->record('profile.created', $actorId, $profile->id, $address, ['account' => (int) $account->id, 'profile' => $profile->name]);

        return $profile;
    }

    /**
     * An administrator renames a profile; its PIN is not needed and stays.
     *
     * @throws IdentityException
     */
    public function renameAsAdmin(int $actorId, User $account, int $id, string $name, ?string $address = null): void
    {
        $before = $this->get($account, $id)->name;
        $errors = [];
        $name   = $this->checkName($account, $name, $id, $errors);

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        $this->profiles->update($id, ['name' => $name, 'updated_at' => $this->timestamp(Time::now()->getTimestamp())]);
        $this->audit->record('profile.renamed', $actorId, $id, $address, [
            'account' => (int) $account->id,
            'from'    => $before,
            'profile' => $name,
        ]);
    }

    /**
     * Returns the profile if the visitor may act on it.
     *
     * @throws IdentityException
     */
    public function authorize(User $account, int $id, Proof $proof): Profile
    {
        $profile = $this->get($account, $id);

        if (! $profile->hasPin()) {
            return $profile;
        }

        if ($proof->password !== '') {
            $this->signIn->verifyPassword($account, $proof->password, $proof->address);
            $this->resetLock($id);

            return $profile;
        }

        if ($proof->pin === '') {
            throw IdentityException::pinRequired();
        }

        $this->verifyPin($account, $id, $proof);

        return $profile;
    }

    /**
     * Verifying a PIN hash is slow on purpose, and a transaction holds the one
     * write lock of the database. So the guess is counted as a failure first,
     * in a short transaction, and verified afterwards: guesses sent in parallel
     * are all counted before any is verified, and no more than the allowed
     * number is ever verified. A correct PIN takes the count back.
     *
     * @throws IdentityException
     */
    private function verifyPin(User $account, int $id, Proof $proof): void
    {
        $db = $this->profiles->connection();
        $db->transException(true)->transStart();

        // A refusal is thrown only after the transaction has ended.
        $guess = $this->countPinAttempt((int) $account->id, $id);

        $db->transComplete();

        if ($guess instanceof IdentityException) {
            throw $guess;
        }

        // The PIN was removed meanwhile.
        if ($guess === null) {
            return;
        }

        if (strlen($proof->pin) <= 8 && $this->pinMatches($proof->pin, $guess['hash'])) {
            $this->resetLock($id);

            return;
        }

        if ($guess['lockSeconds'] === 0) {
            throw IdentityException::invalidPin($guess['attemptsLeft']);
        }

        $this->audit->record('profile.pin_locked', (int) $account->id, $id, $proof->address, ['seconds' => $guess['lockSeconds']]);

        throw IdentityException::pinLocked($guess['lockSeconds']);
    }

    protected function pinMatches(#[SensitiveParameter] string $pin, string $hash): bool
    {
        return password_verify($pin, $hash);
    }

    /**
     * Counts one guess as wrong, locking the profile when it is the last one
     * allowed. Call inside a transaction.
     *
     * @return array{hash: string, attemptsLeft: int, lockSeconds: int}|IdentityException|null
     *         null when the profile has no PIN
     */
    private function countPinAttempt(int $userId, int $id): array|IdentityException|null
    {
        $row = $this->profiles->lockOwned($userId, $id);

        if ($row === null) {
            return IdentityException::profileNotFound();
        }

        if ($row['pin_hash'] === null) {
            return null;
        }

        $now         = Time::now()->getTimestamp();
        $lockedUntil = $row['pin_locked_until'] === null ? 0 : (int) strtotime($row['pin_locked_until']);

        if ($lockedUntil > $now) {
            return IdentityException::pinLocked($lockedUntil - $now);
        }

        $attempts = (int) $row['pin_failed_attempts'] + 1;

        if ($attempts < $this->config->pinMaxAttempts) {
            $this->profiles->update($id, ['pin_failed_attempts' => $attempts]);

            return ['hash' => $row['pin_hash'], 'attemptsLeft' => $this->config->pinMaxAttempts - $attempts, 'lockSeconds' => 0];
        }

        $lockouts = (int) $row['pin_lockouts'] + 1;
        $seconds  = (int) min(
            $this->config->pinLockSeconds * 2 ** min($lockouts - 1, 20),
            $this->config->pinMaxLockSeconds,
        );

        $this->profiles->update($id, [
            'pin_failed_attempts' => 0,
            'pin_lockouts'        => $lockouts,
            'pin_locked_until'    => $this->timestamp($now + $seconds),
        ]);

        return ['hash' => $row['pin_hash'], 'attemptsLeft' => 0, 'lockSeconds' => $seconds];
    }

    private function resetLock(int $id): void
    {
        $this->profiles->update($id, [
            'pin_failed_attempts' => 0,
            'pin_lockouts'        => 0,
            'pin_locked_until'    => null,
        ]);
    }

    /**
     * @param array<string, string> $errors
     */
    private function checkName(User $account, mixed $name, ?int $exceptId, array &$errors): string
    {
        $name = is_string($name) ? trim($name) : '';

        if (
            $name === ''
            || ! mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name) > self::NAME_MAX_LENGTH
            || preg_match('/\p{Cc}/u', $name) === 1
        ) {
            $errors['name'] = lang('Identity.error.profileName', [self::NAME_MAX_LENGTH]);
        } elseif ($this->profiles->nameTaken((int) $account->id, $name, $exceptId)) {
            $errors['name'] = lang('Identity.error.profileNameTaken');
        }

        return $name;
    }

    /**
     * @param array<string, string> $errors
     */
    private function checkAvatar(mixed $avatar, array &$errors): string
    {
        if (! in_array($avatar, $this->config->avatars, true)) {
            $errors['avatar'] = lang('Identity.error.avatar');

            return '';
        }

        return $avatar;
    }

    /**
     * @param array<string, string> $errors
     */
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
     * preferred_subtitle_lang, subtitle_mode, view_mode and autoplay_next.
     *
     * @param array<string, mixed>  $input
     * @param array<string, list<string>|string> $errors
     *
     * @return array<string, mixed> Only the fields that were given.
     */
    private function preferences(array $input, array &$errors): array
    {
        $changes = [];

        // Null or "" means no preferred language.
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

        $choices = ['subtitle_mode' => [self::SUBTITLE_MODES, 'subtitleMode'], 'view_mode' => [self::VIEW_MODES, 'viewMode']];

        foreach ($choices as $field => [$allowed, $message]) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $changes[$field] = $input[$field];

            if (! in_array($input[$field], $allowed, true)) {
                $errors[$field] = lang('Identity.error.' . $message);
            }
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

    /**
     * Null or "" means no PIN.
     *
     * @param array<string, string> $errors
     */
    private function checkPin(#[SensitiveParameter] mixed $pin, array &$errors): string
    {
        if ($pin === null || $pin === '') {
            return '';
        }

        if (! is_string($pin) || preg_match('/\A[0-9]{4,8}\z/', $pin) !== 1) {
            $errors['pin'] = lang('Identity.error.pinFormat');

            return '';
        }

        return $pin;
    }

    private function hashPin(#[SensitiveParameter] string $pin): string
    {
        return password_hash($pin, PASSWORD_ARGON2ID);
    }

    /**
     * With an explicit offset, so the database time zone does not matter.
     */
    private function timestamp(int $epoch): string
    {
        return gmdate('Y-m-d H:i:s', $epoch) . '+00';
    }
}
