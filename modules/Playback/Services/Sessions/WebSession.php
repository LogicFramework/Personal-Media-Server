<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Cookie;

/**
 * Which browser a playback session was started from, so that signing out of one
 * ends only its own sessions. A random cookie of its own: the sign-in session
 * rotates its id, and Shield empties it before it announces a sign-out. Only
 * the hash of the value is stored.
 *
 * A device has no cookie: its sessions carry a hash of its id instead, so that
 * revoking it ends only its own.
 */
final class WebSession
{
    public const COOKIE = 'pms_playback';

    private const PATTERN  = '/^[0-9a-f]{64}$/D';
    private const LIFETIME = 31_536_000;

    public static function ofDevice(int $deviceId): string
    {
        return hash('sha256', 'device:' . $deviceId);
    }

    /** The hash of the device or browser that sent the request, or null for a browser without one. */
    public static function of(RequestInterface $request): ?string
    {
        $device = service('clientContext')->device();

        if ($device !== null) {
            return self::ofDevice($device->id);
        }

        $value = $request instanceof IncomingRequest
            ? $request->getCookie(config(Cookie::class)->prefix . self::COOKIE)
            : null;

        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? hash('sha256', $value) : null;
    }

    /** As of(), giving a browser its cookie first when it has none. */
    public static function remember(RequestInterface $request, ResponseInterface $response): string
    {
        $known = self::of($request);

        if ($known !== null) {
            return $known;
        }

        $value = bin2hex(random_bytes(32));
        // Secure on HTTPS only: the framework refuses to send a Secure cookie over plain
        // HTTP, which the installation on http://localhost uses.
        $secure = $request instanceof IncomingRequest && $request->isSecure();
        $response->setCookie(self::COOKIE, $value, self::LIFETIME, secure: $secure, httponly: true, samesite: 'Lax');

        return hash('sha256', $value);
    }
}
