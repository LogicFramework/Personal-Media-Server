<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use App\Controllers\ReadsInput;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Services\IdentityException;

/**
 * Two-factor sign-in of the signed-in account (ACC-03): setting up the authenticator app, recovery
 * codes and turning it off. Turning it on, renewing the codes and turning it off always ask for the
 * password, also where identity.askPasswordAgain is off: they decide how this account signs in.
 */
class TwoFactorController extends BaseController
{
    use ReadsInput;

    private const ACCOUNT = '/account';
    private const PAGE    = '/account/two-factor';

    /** The enrolment waiting for its first code. */
    public function show(): RedirectResponse|string
    {
        $user    = auth()->user();
        $pending = service('twoFactor')->pendingEnrolment($user);

        if ($pending === null) {
            return redirect()->to(self::ACCOUNT);
        }

        $this->response->setHeader('Cache-Control', 'no-store');

        return view('Modules\Identity\Views\two_factor_setup', [
            'title'   => lang('Identity.twoFactor.setupTitle'),
            'secret'  => $pending['secret'],
            'uri'     => $pending['uri'],
            'qr'      => $this->qr($pending['uri']),
        ]);
    }

    /** POST: a new secret to scan. Changes nothing for sign-in until a code confirms it. */
    public function setup(): RedirectResponse
    {
        try {
            service('twoFactor')->startEnrolment(auth()->user());
        } catch (IdentityException $e) {
            return redirect()->to(self::ACCOUNT)->with('error', $e->getMessage());
        }

        return redirect()->to(self::PAGE);
    }

    /** POST: a code of the new secret and the password turn it on; the recovery codes are shown once. */
    public function enable(): RedirectResponse|ResponseInterface
    {
        $user = auth()->user();

        try {
            $this->checkPassword();
            $codes = service('twoFactor')->confirmEnrolment($user, $this->field('code'), $this->request->getIPAddress());
        } catch (IdentityException $e) {
            return redirect()->to(self::PAGE)->with('error', $e->getMessage());
        }

        return $this->codes($codes, lang('Identity.twoFactor.enabled'));
    }

    public function recoveryCodes(): RedirectResponse|ResponseInterface
    {
        try {
            $this->checkPassword();
            $codes = service('twoFactor')->renewRecoveryCodes(auth()->user(), $this->request->getIPAddress());
        } catch (IdentityException $e) {
            return redirect()->to(self::ACCOUNT)->with('error', $e->getMessage());
        }

        return $this->codes($codes, lang('Identity.twoFactor.renewed'));
    }

    public function disable(): RedirectResponse
    {
        $user = auth()->user();

        try {
            $this->checkPassword();
        } catch (IdentityException $e) {
            return redirect()->to(self::ACCOUNT)->with('error', $e->getMessage());
        }

        service('twoFactor')->disable((int) $user->id, (int) $user->id, 'self', $this->request->getIPAddress());

        return redirect()->to(self::ACCOUNT)->with('message', lang('Identity.twoFactor.disabled'));
    }

    /**
     * The password of the signed-in account, counted like every re-entry.
     *
     * @throws IdentityException
     */
    private function checkPassword(): void
    {
        if ($this->field('password') === '') {
            throw IdentityException::invalidPassword();
        }

        service('signIn')->verifyPassword(auth()->user(), $this->field('password'), $this->request->getIPAddress());
    }

    /**
     * The recovery codes, in the answer to the form that made them: never stored, never cached.
     *
     * @param list<string> $codes
     */
    private function codes(array $codes, string $message): ResponseInterface
    {
        return $this->response
            ->setHeader('Cache-Control', 'no-store')
            ->setBody(view('Modules\Identity\Views\two_factor_codes', [
                'title'   => lang('Identity.twoFactor.codesTitle'),
                'codes'   => $codes,
                'message' => $message,
            ]));
    }

    /** The otpauth link as a QR code, an SVG in a data: address (the policy allows data: images). */
    private function qr(string $uri): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd())))->writeString($uri);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
