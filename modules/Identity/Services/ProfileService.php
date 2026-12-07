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
     * @param array<string, mixed> $input name, avatar and optionally pin and locale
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
        $subs   = $this->checkSubtitleLanguage($input['preferred_subtitle_lang'] ?? null, $errors);

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        $id = $this->profiles->insert([
            'user_id'  => (int) $account->id,
            'name'     => $name,
            'avatar'   => $avatar,
            'locale'   => $locale,
            'preferred_subtitle_lang' => $subs,
            'pin_hash' => $pin === '' ? null : $this->hashPin($pin),
        ], true);

        return $this->get($account, (int) $id);
    }

    /**
     * Changes the given fields only. A "pin" of null or "" removes the PIN.
     * A protected profile needs its PIN or the account password.
     *
     * @param array<string, mixed> $input any of name, avatar, locale, preferred_subtitle_lang, pin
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

        if (array_key_exists('preferred_subtitle_lang', $input)) {
            $changes['preferred_subtitle_lang'] = $this->checkSubtitleLanguage($input['preferred_subtitle_lang'], $errors);
        }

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

    private function verifyPin(User $account, int $id, Proof $proof): void
    {
        $db = $this->profiles->connection();
        $db->transException(true)->transStart();

        // The failure is thrown only after the transaction has committed the counters.
        $failure = $this->countPinAttempt((int) $account->id, $id, $proof);

        $db->transComplete();

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function countPinAttempt(int $userId, int $id, Proof $proof): ?IdentityException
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

        if (strlen($proof->pin) <= 8 && password_verify($proof->pin, $row['pin_hash'])) {
            $this->resetLock($id);

            return null;
        }

        $attempts = (int) $row['pin_failed_attempts'] + 1;

        if ($attempts < $this->config->pinMaxAttempts) {
            $this->profiles->update($id, ['pin_failed_attempts' => $attempts]);

            return IdentityException::invalidPin($this->config->pinMaxAttempts - $attempts);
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
        $this->audit->record('profile.pin_locked', $userId, $id, $proof->address, ['seconds' => $seconds]);

        return IdentityException::pinLocked($seconds);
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
     * Null or "" means no preferred language.
     *
     * @param array<string, mixed> $errors
     */
    private function checkSubtitleLanguage(mixed $language, array &$errors): ?string
    {
        if ($language === null || $language === '') {
            return null;
        }

        if (! in_array($language, config(Identity::class)->subtitleLanguages, true)) {
            $errors['preferred_subtitle_lang'] = lang('Identity.error.subtitleLanguage');

            return null;
        }

        return $language;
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
