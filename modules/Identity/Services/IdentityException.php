<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use App\Support\Refusal;

/**
 * A refused identity operation. The code is stable; the message is translated.
 */
final class IdentityException extends Refusal
{
    /**
     * @param array<string, string> $errors Messages keyed by field name
     * @param array<string, mixed>  $extra  further members of the problem document
     */
    protected function __construct(string $errorCode, int $status, string $message, array $errors = [], int $retryAfter = 0, array $extra = [])
    {
        parent::__construct($errorCode, $status, $message, $errors, $retryAfter, $extra);
    }

    /**
     * @param array<string, string> $errors
     */
    public static function invalid(array $errors): self
    {
        return new self('validation_failed', 422, implode(' ', $errors), $errors);
    }

    public static function invalidCredentials(): self
    {
        return new self('invalid_credentials', 401, lang('Identity.error.invalidCredentials'));
    }

    public static function invalidPassword(): self
    {
        return new self('invalid_password', 403, lang('Identity.error.invalidPassword'));
    }

    public static function tooManyAttempts(int $retryAfter): self
    {
        return new self(
            'too_many_attempts',
            429,
            lang('Identity.error.tooManyAttempts', [$retryAfter]),
            retryAfter: $retryAfter,
        );
    }

    public static function setupClosed(): self
    {
        return new self('setup_closed', 404, lang('Identity.setup.closed'));
    }

    public static function invalidSetupCode(): self
    {
        return new self('invalid_setup_code', 403, lang('Identity.setup.badCode'));
    }

    public static function accountNotFound(): self
    {
        return new self('not_found', 404, lang('Identity.error.accountNotFound'));
    }

    public static function ownAccount(): self
    {
        return new self('own_account', 403, lang('Identity.error.ownAccount'));
    }

    public static function notAdministrator(): self
    {
        return new self('forbidden', 403, lang('Identity.error.forbidden'));
    }

    public static function confirmationRequired(): self
    {
        return new self('password_confirmation_required', 403, lang('Identity.error.confirmationRequired'));
    }

    /** What a television or a paired device may not do. */
    public static function viewOnly(): self
    {
        return new self('forbidden', 403, lang('Identity.error.viewOnly'));
    }

    public static function profileNotFound(): self
    {
        return new self('not_found', 404, lang('Identity.error.profileNotFound'));
    }

    public static function deviceNotFound(): self
    {
        return new self('not_found', 404, lang('Identity.error.deviceNotFound'));
    }

    /** A six-digit email sign-in code typed where a device code belongs. */
    public static function pairingCodeInvalid(): self
    {
        return new self('pairing_code_invalid', 422, lang('Identity.error.pairingCodeInvalid'));
    }

    public static function pairingDenied(): self
    {
        return new self('access_denied', 403, lang('Identity.error.pairingDenied'));
    }

    /** The account has as many devices as its member limit allows. */
    public static function deviceLimit(int $limit): self
    {
        return new self('device_limit_reached', 409, lang('Identity.error.deviceLimit', [$limit]));
    }

    /** A pairing code that ran out, was used or never existed. */
    public static function pairingExpired(): self
    {
        return new self('expired', 410, lang('Identity.error.pairingExpired'));
    }

    public static function pinRequired(): self
    {
        return new self('pin_required', 403, lang('Identity.error.pinRequired'));
    }

    public static function invalidPin(int $attemptsLeft): self
    {
        return new self('invalid_pin', 403, lang('Identity.error.invalidPin', [$attemptsLeft]));
    }

    public static function pinLocked(int $retryAfter): self
    {
        return new self(
            'pin_locked',
            429,
            lang('Identity.error.pinLocked', [(int) ceil($retryAfter / 60)]),
            retryAfter: $retryAfter,
        );
    }

    /** A wrong authenticator or recovery code; the challenge may be tried again. */
    public static function twoFactorInvalid(int $attemptsLeft): self
    {
        return new self('two_factor_invalid', 422, lang('Identity.twoFactor.invalid'), extra: ['attempts_left' => $attemptsLeft]);
    }

    /** The second step of a sign-in ran out, was used, was locked by wrong codes or never existed. */
    public static function twoFactorExpired(): self
    {
        return new self('two_factor_expired', 410, lang('Identity.twoFactor.expired'));
    }

    /** Only some accounts may turn two-factor sign-in on (administrators, in this version). */
    public static function twoFactorNotAllowed(): self
    {
        return new self('two_factor_not_allowed', 403, lang('Identity.twoFactor.notAllowed'));
    }

    /** Turning on what is on, or confirming an enrolment that is not waiting. */
    public static function twoFactorState(): self
    {
        return new self('conflict', 409, lang('Identity.twoFactor.state'));
    }
}
