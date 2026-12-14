<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use Closure;
use Throwable;

/**
 * Verifies a reCAPTCHA answer on the server (never trusts the browser). It fails closed: a wrong
 * answer is `captcha_failed`, an unreachable Google is `captcha_unavailable`; neither lets a login
 * through. The host's recovery command (pms:admin:recovery) exists for a lockout by such an outage.
 */
final class Captcha
{
    public const ACTION    = 'login';
    private const MIN_SCORE = 0.5;
    private const ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

    /**
     * @param Closure(string, array<string, string>): ?array<string, mixed> $post Sends the form
     *        to Google and returns the decoded JSON, or null when it cannot be reached.
     */
    public function __construct(
        private readonly CaptchaSettings $settings,
        private readonly ?Closure $post = null,
    ) {
    }

    public function isRequired(): bool
    {
        return $this->settings->isEnabled();
    }

    /** @throws AccessException */
    public function check(string $token, string $address, bool $nativeCannot = false): void
    {
        if (! $this->settings->isEnabled()) {
            return;
        }

        if ($token === '') {
            throw AccessException::make('captcha_required', 400, ['hint' => 'native_authorization']);
        }

        if (strlen($token) > 4096) {
            throw AccessException::make('captcha_failed', 403);
        }

        $answer = ($this->post ?? self::send(...))(self::ENDPOINT, [
            'secret'   => $this->settings->secret(),
            'response' => $token,
            'remoteip' => $address,
        ]);

        if ($answer === null) {
            throw AccessException::make('captcha_unavailable', 503);
        }

        if (($answer['success'] ?? false) !== true) {
            throw AccessException::make('captcha_failed', 403);
        }

        // v3 never asks the person anything: it scores the visit, so the score and the action
        // the page asked for must both be right, or a token taken from another page would pass.
        if (
            $this->settings->version() === CaptchaSettings::V3
            && (($answer['action'] ?? '') !== self::ACTION || (float) ($answer['score'] ?? 0) < self::MIN_SCORE)
        ) {
            throw AccessException::make('captcha_failed', 403);
        }
    }

    /** @return array<string, mixed>|null */
    private static function send(string $url, array $form): ?array
    {
        try {
            $response = service('curlrequest', ['timeout' => 6, 'connect_timeout' => 4, 'http_errors' => false])
                ->post($url, ['form_params' => $form]);
            $json     = json_decode((string) $response->getBody(), true);

            return $response->getStatusCode() === 200 && is_array($json) ? $json : null;
        } catch (Throwable $e) {
            log_message('warning', 'reCAPTCHA could not be reached: ' . $e::class);

            return null;
        }
    }
}
