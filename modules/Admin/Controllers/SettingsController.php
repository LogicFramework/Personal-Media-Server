<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\Pms;
use Modules\Admin\Config\Services;
use Modules\Admin\Services\ServerSettings;
use Modules\Library\Support\MediaRoots;

/**
 * Limits an administrator can change while the server runs (ADM-01).
 */
class SettingsController extends AdminController
{
    private const ADDRESS = '/admin/settings';

    public function index(): string
    {
        $config = config(Pms::class);
        $roots  = new MediaRoots($config->mediaRoots);
        $typed  = session('old_settings');

        return $this->page('settings', 'settings', lang('Admin.settings.title'), [
            'fields' => ServerSettings::FIELDS,
            'values' => (is_array($typed) ? $typed : []) + Services::serverSettings()->values(),
            'roots'  => array_map(
                static fn (int|string $key): string => $key . ': ' . $roots->configuredPath((string) $key, ''),
                $roots->keys(),
            ),
            'cachePath' => $config->cachePath,
        ]);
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

    public function reset(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        Services::serverSettings()->reset($this->actorId(), $this->address());

        return $this->done(self::ADDRESS, lang('Admin.settings.wasReset'));
    }
}
