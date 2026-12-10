<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Config\App;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\Profile;
use Modules\Identity\Services\ProfileService;
use Modules\Identity\Services\Proof;

class ProfileController extends BaseController
{
    use ReadsInput;

    private const PREFERENCES = ['preferred_audio_lang', 'preferred_subtitle_lang', 'subtitle_mode', 'view_mode', 'autoplay_next'];

    public function index(): string
    {
        return view('Modules\Identity\Views\profiles\index', [
            'title'    => lang('Identity.profiles.choose'),
            'profiles' => service('profiles')->list($this->account()),
        ]);
    }

    public function new(): string
    {
        return $this->form(null);
    }

    public function create(): RedirectResponse
    {
        try {
            service('profiles')->create($this->account(), [
                'name'   => $this->field('name'),
                'avatar' => $this->field('avatar'),
                'pin'    => $this->field('pin'),
                // A form without a language keeps the one the page was shown in.
                'locale' => $this->field('locale') ?: $this->request->getLocale(),
            ] + $this->preferences());
        } catch (IdentityException $e) {
            return $this->back('/profiles/new', $e);
        }

        return redirect()->to('/profiles')->with('message', lang('Identity.profiles.created'));
    }

    public function pin(int $id): RedirectResponse|string
    {
        $profile = $this->find($id);

        if (! $profile->hasPin()) {
            return redirect()->to('/profiles');
        }

        return view('Modules\Identity\Views\profiles\pin', [
            'title'   => lang('Identity.pin.title'),
            'profile' => $profile,
        ]);
    }

    public function select(int $id): RedirectResponse
    {
        $profile = $this->find($id);
        $proof   = new Proof($this->field('pin'), $this->field('password'), $this->request->getIPAddress());

        try {
            service('profiles')->authorize($this->account(), $id, $proof);
        } catch (IdentityException $e) {
            return redirect()->to($profile->hasPin() ? "/profiles/{$id}/pin" : '/profiles')
                ->with('error', $e->getMessage());
        }

        service('activeProfile')->activate($profile);

        return redirect()->to('/')->withCookies();
    }

    public function edit(int $id): string
    {
        return $this->form($this->find($id));
    }

    public function update(int $id): RedirectResponse
    {
        $this->find($id);

        $input = ['name' => $this->field('name'), 'avatar' => $this->field('avatar')];

        if ($this->field('locale') !== '') {
            $input['locale'] = $this->field('locale');
        }

        $input += $this->preferences();

        // An empty PIN field keeps the current PIN; removing it is an explicit choice.
        if ($this->field('remove_pin') === '1') {
            $input['pin'] = null;
        } elseif ($this->field('pin') !== '') {
            $input['pin'] = $this->field('pin');
        }

        try {
            $profile = service('profiles')->update($this->account(), $id, $input, $this->proof());
        } catch (IdentityException $e) {
            return $this->back("/profiles/{$id}/edit", $e);
        }

        service('activeProfile')->refresh($profile);

        return redirect()->to('/profiles')->with('message', lang('Identity.profiles.saved'))->withCookies();
    }

    public function delete(int $id): RedirectResponse
    {
        $this->find($id);

        try {
            service('profiles')->delete($this->account(), $id, $this->proof());
        } catch (IdentityException $e) {
            return $this->back("/profiles/{$id}/edit", $e);
        }

        return redirect()->to('/profiles')->with('message', lang('Identity.profiles.deleted'));
    }

    /**
     * The preferences the form sent; an empty language means no preference.
     *
     * @return array<string, string>
     */
    private function preferences(): array
    {
        $sent = [];

        foreach (self::PREFERENCES as $name) {
            if ($this->request->getPost($name) !== null) {
                $sent[$name] = $this->field($name);
            }
        }

        return $sent;
    }

    private function account(): User
    {
        // The global filter guarantees a signed-in account.
        return auth()->user();
    }

    private function proof(): Proof
    {
        return new Proof($this->field('current_pin'), $this->field('password'), $this->request->getIPAddress());
    }

    private function find(int $id): Profile
    {
        try {
            return service('profiles')->get($this->account(), $id);
        } catch (IdentityException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }
    }

    private function form(?Profile $profile): string
    {
        return view('Modules\Identity\Views\profiles\form', [
            'title'   => lang($profile === null ? 'Identity.profiles.add' : 'Identity.profiles.edit'),
            'profile' => $profile,
            'avatars' => config(Identity::class)->avatars,
            'locales' => config(App::class)->supportedLocales,
            'subtitleLanguages' => config(Identity::class)->subtitleLanguages,
            'subtitleModes'     => ProfileService::SUBTITLE_MODES,
            'viewModes'         => ProfileService::VIEW_MODES,
        ]);
    }

    private function back(string $to, IdentityException $e): RedirectResponse
    {
        return redirect()->to($to)
            ->with('error', $e->getMessage())
            ->with('old_name', mb_substr($this->field('name'), 0, 30))
            ->with('old_avatar', $this->field('avatar'))
            ->with('old_locale', $this->field('locale'))
            ->with('old_preferences', $this->preferences());
    }
}
