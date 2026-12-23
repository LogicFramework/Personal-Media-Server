<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use App\Support\Demo;
use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Services\PairingState;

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
            // Revision 2: a password is for administrators, behind the CAPTCHA when the server has one.
            service('captcha')->check($this->text($body, 'captcha_token'), $address);
            $login   = service('accessLogin');
            $account = $login->adminPassword($this->text($body, 'username'), $this->text($body, 'password'), $address);
            // With two-factor sign-in on, this refuses with two_factor_required (POST api/v1/auth/two-factor).
            $client = ['kind' => 'device', 'name' => $this->text($body, 'name'), 'platform' => $this->text($body, 'platform')];

            return $this->response
                ->setStatusCode(201)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON($login->complete($account, $client, $address));
        });
    }

    /** Anonymous: a code for a television to show. */
    public function pair(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body    = $this->body();
            $pairing = service('pairing')->start($this->text($body, 'name'), $this->text($body, 'platform'), $this->request->getIPAddress());

            return $this->response
                ->setStatusCode(201)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON([
                    'device_code'      => $pairing->deviceCode,
                    'user_code'        => $pairing->userCode,
                    'verification_url' => site_url('pair'),
                    'expires_in'       => $pairing->expiresIn,
                    'interval'         => $pairing->interval,
                ]);
        });
    }

    /** Anonymous: the television asks whether its code has been approved. */
    public function pairToken(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $result = service('pairing')->redeem($this->text($this->body(), 'device_code'), $this->request->getIPAddress());

            return match ($result) {
                PairingState::Pending => $this->response
                    ->setStatusCode(202)
                    ->setHeader('Cache-Control', 'no-store')
                    ->setJSON(['status' => 'authorization_pending']),
                PairingState::Denied  => throw IdentityException::pairingDenied(),
                PairingState::Expired => throw IdentityException::pairingExpired(),
                default               => $this->issued(200, $result, auth()->getProvider()->findById($result->device->userId)),
            };
        });
    }

    public function index(): ResponseInterface
    {
        $current = service('clientContext')->device()?->id;
        $devices = array_map(
            fn (Device $device): array => $this->describeDevice($device, $current),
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

            // The demo's one account is everybody's: nobody there removes another one's device.
            if (Demo::on() && $current?->id !== $id) {
                return Problem::response(403, 'demo_mode', lang('App.demo.refused'));
            }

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

    /** The one answer that carries a token. */
    private function issued(int $status, IssuedDevice $issued, User $account): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON([
                'token'   => $issued->token,
                'device'  => $this->summary($issued->device),
                'account' => $this->describeAccount($account),
            ]);
    }
}
