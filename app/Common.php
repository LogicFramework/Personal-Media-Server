<?php

/**
 * The goal of this file is to allow developers a location
 * where they can overwrite core procedural functions and
 * replace them with their own. This file is loaded during
 * the bootstrap process and is called during the framework's
 * execution.
 *
 * This can be looked at as a `master helper` file that is
 * loaded early on, and may also contain additional functions
 * that you'd like to use throughout your entire application
 *
 * @see: https://codeigniter.com/user_guide/extending/common.html
 */

if (! function_exists('icon')) {
    /**
     * A decorative icon from the sprite in public/assets/icons.svg.
     */
    function icon(string $name): string
    {
        return '<svg class="pms-icon" aria-hidden="true" focusable="false">'
            . '<use href="/assets/icons.svg#' . esc($name, 'attr') . '"></use></svg>';
    }
}

if (! function_exists('art_tone')) {
    /**
     * Which of the eight flat colors (.pms-art-1 to .pms-art-8) stands in for a missing picture.
     * Taken from the name, so a title has the same color in every row and list.
     */
    function art_tone(string $name): int
    {
        return crc32(mb_strtolower(trim($name))) % 8 + 1;
    }
}

if (! function_exists('tv_mode')) {
    /**
     * Whether pages are laid out for a television remote: what the visitor chose in the profile
     * menu, otherwise a guess from the browser's name. Television browsers name themselves in many
     * ways; the list covers the common ones (validate on each device).
     */
    function tv_mode(): bool
    {
        $request = service('request');

        if (! $request instanceof \CodeIgniter\HTTP\IncomingRequest) {
            return false;
        }

        $chosen = $request->getCookie('pms_tv');

        if ($chosen === '1' || $chosen === '0') {
            return $chosen === '1';
        }

        return preg_match('/Android TV|GoogleTV|Google TV|\bAFT[A-Z]|SMART-TV|SmartTV|Tizen|Web0S|webOS|BRAVIA|HbbTV|CrKey|Large Screen/i', (string) $request->getUserAgent()) === 1;
    }
}
