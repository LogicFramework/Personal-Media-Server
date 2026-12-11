<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Admin\Config\Services;
use Modules\Admin\Services\ServerSettings;

/**
 * Limits an administrator can change while the server runs (ADM-01).
 */
class SettingsController extends AdminController
{
    private const ADDRESS = '/admin/settings';

    public function index(): string
    {
        $overview = Services::serverSettings()->overview();
        $typed    = session('old_settings');
        // What was typed into a refused form comes back.
        $overview['values'] = (is_array($typed) ? $typed : []) + $overview['values'];

        return $this->page('settings', 'settings', lang('Admin.settings.title'), ['fields' => ServerSettings::FIELDS] + $overview);
    }

    public function save(): RedirectResponse
    {
        $input = [];

        foreach (array_keys(ServerSettings::FIELDS) as $name) {
            $input[$name] = mb_substr($this->field($name), 0, 12);
        }

        $refusal = $this->unconfirmed();
        $errors  = $refusal === null ? Services::serverSettings()->save($this->actorId(), $input, $this->address()) : [$refusal];

        if ($errors !== []) {
            return $this->failed(self::ADDRESS, implode(' ', $errors))->with('old_settings', $input);
        }

        return $this->done(self::ADDRESS, lang('Admin.settings.saved'));
    }

    public function saveCast(): RedirectResponse
    {
        $refusal = $this->unconfirmed() ?? Services::serverSettings()->saveCast(
            $this->actorId(),
            $this->field('castEnabled') === '1',
            $this->field('castDevice'),
            $this->address(),
        );

        return $refusal === null
            ? $this->done(self::ADDRESS, lang('Admin.settings.saved'))
            : $this->failed(self::ADDRESS, $refusal);
    }

    public function saveTranscoding(): RedirectResponse
    {
        $refusal = $this->unconfirmed() ?? Services::serverSettings()->saveTranscoding(
            $this->actorId(),
            $this->field('videoTranscodeEnabled') === '1',
            $this->field('videoTranscodeMaxHeight'),
            $this->field('videoEncoder'),
            $this->address(),
        );

        return $refusal === null
            ? $this->done(self::ADDRESS, lang('Admin.settings.saved'))
            : $this->failed(self::ADDRESS, $refusal);
    }

    public function reset(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        Services::serverSettings()->reset($this->actorId(), $this->address());

        return $this->done(self::ADDRESS, lang('Admin.settings.wasReset'));
    }
}
