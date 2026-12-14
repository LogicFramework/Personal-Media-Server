<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\ProfileService;

/**
 * What a signed-in account changes about itself: its one identity, its sessions and (for an
 * administrator only) its password. Members have no password. The global filter guarantees the account.
 */
class AccountController extends BaseController
{
    use ReadsInput;

    private const ADDRESS = '/account';

    public function show(): string
    {
        $user   = auth()->user();
        $config = config(Identity::class);
        $device = service('clientContext')->device();

        return view('Modules\Identity\Views\account', [
            'title'             => lang('Identity.account.title'),
            'isAdmin'           => $user->inGroup('admin'),
            'identity'          => service('profiles')->identity($user),
            'avatars'           => $config->avatars,
            'languages'         => $config->subtitleLanguages,
            'locales'           => config('App')->supportedLocales,
            'subtitleModes'     => ProfileService::SUBTITLE_MODES,
            'viewModes'         => ProfileService::VIEW_MODES,
            'sessions'          => service('sessionRegistry')->list((int) $user->id, ...$this->current($device?->id)),
            'devices'           => service('devices')->forAccount((int) $user->id),
            'email'             => service('members')->realEmail((int) $user->id) ?? '',
        ]);
    }

    public function identity(): RedirectResponse
    {
        $input = [
            'display_name'            => $this->field('display_name'),
            'avatar'                  => $this->field('avatar'),
            'locale'                  => $this->field('locale'),
            'preferred_audio_lang'    => $this->field('preferred_audio_lang'),
            'preferred_subtitle_lang' => $this->field('preferred_subtitle_lang'),
            'subtitle_mode'           => $this->field('subtitle_mode'),
            'view_mode'               => $this->field('view_mode'),
            'autoplay_next'           => $this->field('autoplay_next') === '1' ? '1' : '0',
        ];

        try {
            service('profiles')->update(auth()->user(), $input);
        } catch (IdentityException $e) {
            return redirect()->to(self::ADDRESS)->with('error', $e->getMessage());
        }

        return redirect()->to(self::ADDRESS)->with('message', lang('Identity.account.identitySaved'));
    }

    /** An administrator states the address sign-in codes are sent to; the password confirms it is them. */
    public function email(): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->inGroup('admin')) {
            return redirect()->to(self::ADDRESS)->with('error', lang('Identity.account.noPassword'));
        }

        try {
            // Throws on a wrong password, and counts the attempt like a sign-in does.
            service('signIn')->verifyCredentials((string) $user->username, $this->field('current_password'), $this->request->getIPAddress());
            service('members')->changeEmail((int) $user->id, (int) $user->id, $this->field('email'), $this->request->getIPAddress());
        } catch (IdentityException | \Modules\Access\Services\AccessException $e) {
            return redirect()->to(self::ADDRESS)->with('error', $e->getMessage());
        }

        return redirect()->to(self::ADDRESS)->with('message', lang('Identity.account.emailSaved'));
    }

    public function password(): RedirectResponse
    {
        // Members have no password; only an administrator changes one. Passwords never reach the session.
        if (! auth()->user()->inGroup('admin')) {
            return redirect()->to(self::ADDRESS)->with('error', lang('Identity.account.noPassword'));
        }

        try {
            if ($this->field('new_password') !== $this->field('new_password_again')) {
                throw IdentityException::invalid(['password' => lang('Identity.cli.mismatch')]);
            }

            service('accounts')->changeOwnPassword(
                (int) auth()->user()->id,
                $this->field('current_password'),
                $this->field('new_password'),
                $this->request->getIPAddress(),
            );
        } catch (IdentityException $e) {
            return redirect()->to(self::ADDRESS)->with('error', $e->getMessage());
        }

        session()->regenerate(true);

        return redirect()->to(self::ADDRESS)->with('message', lang('Identity.account.passwordChanged'))->withCookies();
    }

    public function revokeSession(string $id): RedirectResponse
    {
        $revoked = service('sessionRegistry')->revoke((int) auth()->user()->id, $id, $this->request->getIPAddress());

        // Ending this very browser session sends the person to the sign-in page by itself.
        return redirect()->to(self::ADDRESS)->with(
            $revoked ? 'message' : 'error',
            lang($revoked ? 'Identity.account.sessionRevoked' : 'Identity.account.sessionMissing'),
        );
    }

    public function revokeOtherSessions(): RedirectResponse
    {
        $device = service('clientContext')->device();
        $n      = service('sessionRegistry')->revokeOthers((int) auth()->user()->id, ...[...$this->current($device?->id), $this->request->getIPAddress()]);

        return redirect()->to(self::ADDRESS)->with('message', lang('Identity.account.othersRevoked', [$n]));
    }

    /** @return array{0: ?int, 1: ?int} the register id of this browser session, or the id of this device */
    private function current(?int $deviceId): array
    {
        return $deviceId === null
            ? [service('signIn')->currentWebSessionId() ?: null, null]
            : [null, $deviceId];
    }
}
