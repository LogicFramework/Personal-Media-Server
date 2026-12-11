<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

/**
 * What a view device may call: watching, and nothing that manages the account.
 * Deny by default: a route that is not listed here is refused. Narrower rules
 * (which profile fields, which device) are in the controllers.
 */
final class ViewScope
{
    private const ID = '[0-9]+';

    /** A playback session id (a UUID). */
    private const SESSION = '[0-9A-Za-z\-]+';

    /** Method => paths after api/v1/, as regular expressions. */
    private const ALLOWED = [
        'GET'    => [
            'me',
            'profiles',
            'devices',
            'continue-watching|history|favorites|watchlist',
            'libraries|titles|genres|years',
            'home|search|collections(?:/' . self::ID . ')?',
            'titles/' . self::ID . '(?:/(?:children|state|next))?',
            'playback/' . self::SESSION,
            'files/' . self::ID . '/subtitle-search',
            'subtitle-downloads/' . self::ID,
        ],
        'POST'   => [
            'auth/logout',
            'profiles/' . self::ID . '/select',
            'playback',
            'playback/' . self::SESSION . '/seek',
            'files/' . self::ID . '/(?:subtitle-search|subtitle-downloads)',
        ],
        'PUT'    => ['titles/' . self::ID . '/(?:watched|favorite|watchlist)'],
        'PATCH'  => ['profiles/' . self::ID],
        'DELETE' => [
            'devices/' . self::ID,
            'titles/' . self::ID . '/(?:watched|favorite|watchlist|continue)',
            'playback/' . self::SESSION,
        ],
    ];

    /**
     * @param string $method as the router sees it, in capitals
     * @param string $path   without a leading or trailing slash
     */
    public static function allows(string $method, string $path): bool
    {
        foreach (self::ALLOWED[$method] ?? [] as $pattern) {
            if (preg_match('#\Aapi/v1/(?:' . $pattern . ')\z#', $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
