<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;

/**
 * The apps and televisions of the signed-in account, and signing in with a token.
 */
class DeviceController extends ApiController
{
    /** Anonymous: a username and password for a new device token. */
    public function create(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body    = $this->body();
            $address = $this->request->getIPAddress();
            $account = service('signIn')->verifyCredentials($this->text($body, 'username'), $this->text($body, 'password'), $address);
            $issued  = service('devices')->create($account, $this->text($body, 'name'), $this->text($body, 'platform'), false, $address);

            return $this->response
                ->setStatusCode(201)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON([
                    'token'   => $issued->token,
                    'device'  => $this->summary($issued->device),
                    'account' => $this->describeAccount($account),
                ]);
        });
    }

    public function index(): ResponseInterface
    {
        $current = service('clientContext')->device()?->id;
        $devices = array_map(
            fn (Device $device): array => $this->summary($device) + [
                'created_at'   => $this->iso(Time::createFromTimestamp($device->createdAt)),
                'last_used_at' => $device->lastUsedAt === null ? null : $this->iso(Time::parse($device->lastUsedAt)),
                'current'      => $device->id === $current,
            ],
            service('devices')->forAccount((int) $this->account()->id),
        );

        return $this->response->setJSON([
            'data' => $devices,
            'meta' => ['page' => 1, 'per_page' => count($devices), 'total' => count($devices)],
        ]);
    }

    public function delete(int $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $current = service('clientContext')->device();

            // A view device may sign itself out, nothing more.
            if ($current !== null && $current->isView() && $current->id !== $id) {
                throw IdentityException::viewOnly();
            }

            if (! service('devices')->revoke((int) $this->account()->id, $id, $this->request->getIPAddress())) {
                throw IdentityException::deviceNotFound();
            }

            return $this->noContent();
        });
    }

    private function iso(Time $time): string
    {
        return $time->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
