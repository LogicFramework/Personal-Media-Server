<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use Modules\Identity\Services\IdentityException;

/**
 * The password asked again before destructive actions and changes of access
 * (docs/SECURITY.md). For controllers that also use App\Controllers\ReadsInput.
 */
trait ConfirmsPassword
{
    /**
     * @return string|null why the action may not go on; null when the password
     *                     was entered recently or is entered correctly now
     */
    protected function unconfirmed(): ?string
    {
        $signIn = service('signIn');

        if ($signIn->isPasswordRecentlyConfirmed()) {
            return null;
        }

        if ($this->field('password') === '') {
            return lang('Identity.error.confirmationRequired');
        }

        try {
            $signIn->confirmPassword(auth()->user(), $this->field('password'), $this->request->getIPAddress());
        } catch (IdentityException $e) {
            return $e->getMessage();
        }

        return null;
    }
}
