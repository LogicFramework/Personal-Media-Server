<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;
use Modules\Admin\Services\ServerSettings;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Controllers\Api\ManagementController;
use Modules\Playback\Services\Decision\TranscodeSettings;

/**
 * The limits an administrator can change while the server runs (ADM-01), in the
 * units of the web form. A body that replaces a group of settings has to be
 * complete: what it leaves out is never read as "off".
 */
class SettingsController extends ManagementController
{
    public function index(): ResponseInterface
    {
        $overview = Services::serverSettings()->overview();
        $values   = [];
        $ranges   = [];

        foreach (ServerSettings::FIELDS as $name => [, $minimum, $maximum]) {
            $values[ServerSettings::API_NAMES[$name]] = $overview['values'][$name];
            $ranges[ServerSettings::API_NAMES[$name]] = ['min' => $minimum, 'max' => $maximum];
        }

        $video = $overview['transcode'];
        $cast  = $overview['cast'];

        return $this->response->setJSON([
            'values'      => $values,
            'ranges'      => $ranges,
            'transcoding' => [
                'enabled'    => $video['enabled'],
                'max_height' => $video['maxHeight'],
                'heights'    => $video['heights'],
                'encoder'    => $video['encoder'],
                'encoders'   => $video['encoders'],
            ],
            'cast' => [
                'enabled'  => $cast['enabled'],
                'device'   => $cast['device'],
                'devices'  => $cast['devices'],
                'problem'  => $cast['problem'],
                'base_url' => $cast['baseUrl'],
            ],
            'media_roots' => $overview['roots'],
            'cache_path'  => $overview['cachePath'],
        ]);
    }

    public function update(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            $body       = $this->body();
            $settings   = Services::serverSettings();
            $properties = array_flip(ServerSettings::API_NAMES);
            // What is not sent stays as it is.
            $input  = array_map(strval(...), $settings->values());
            $errors = $body === [] ? ['body' => lang('Admin.settings.api.empty')] : [];

            foreach ($body as $name => $value) {
                if (! isset($properties[$name])) {
                    $errors[$name] = lang('Admin.settings.api.unknown');
                } elseif (! is_int($value)) {
                    $errors[$name] = lang('Admin.settings.api.wholeNumber');
                } else {
                    $input[$properties[$name]] = (string) $value;
                }
            }

            if ($errors !== []) {
                throw IdentityException::invalid($errors);
            }

            foreach ($settings->save((int) $this->account()->id, $input, $this->request->getIPAddress()) as $property => $message) {
                $errors[ServerSettings::API_NAMES[$property]] = $message;
            }

            if ($errors !== []) {
                throw IdentityException::invalid($errors);
            }

            return $this->index();
        });
    }

    public function updateCast(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            $body    = $this->body();
            $enabled = $body['enabled'] ?? null;
            $device  = $body['device'] ?? null;
            $errors  = [];

            if (! is_bool($enabled)) {
                $errors['enabled'] = lang('Admin.settings.api.yesOrNo');
            }

            if (! is_string($device)) {
                $errors['device'] = lang('Admin.settings.api.text');
            }

            if ($errors !== []) {
                throw IdentityException::invalid($errors);
            }

            $refusal = Services::serverSettings()->saveCast((int) $this->account()->id, $enabled, $device, $this->request->getIPAddress());

            if ($refusal !== null) {
                throw IdentityException::invalid(['device' => $refusal]);
            }

            return $this->index();
        });
    }

    public function updateTranscoding(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            $body    = $this->body();
            $enabled = $body['enabled'] ?? null;
            $height  = $body['max_height'] ?? null;
            $encoder = $body['encoder'] ?? null;
            $errors  = [];

            if (! is_bool($enabled)) {
                $errors['enabled'] = lang('Admin.settings.api.yesOrNo');
            }

            if (! is_int($height)) {
                $errors['max_height'] = lang('Admin.settings.api.wholeNumber');
            }

            if (! is_string($encoder)) {
                $errors['encoder'] = lang('Admin.settings.api.text');
            }

            if ($errors !== []) {
                throw IdentityException::invalid($errors);
            }

            $refusal = Services::serverSettings()->saveTranscoding(
                (int) $this->account()->id,
                $enabled,
                (string) $height,
                $encoder,
                $this->request->getIPAddress(),
            );

            if ($refusal !== null) {
                // The service has one message for both choices.
                $field = in_array($height, TranscodeSettings::HEIGHTS, true) ? 'encoder' : 'max_height';

                throw IdentityException::invalid([$field => $refusal]);
            }

            return $this->index();
        });
    }

    public function reset(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();
            Services::serverSettings()->reset((int) $this->account()->id, $this->request->getIPAddress());

            return $this->index();
        });
    }
}
