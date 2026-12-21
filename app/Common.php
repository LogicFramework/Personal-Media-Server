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

if (! function_exists('asset')) {
    /**
     * The address of a script or stylesheet under /assets/, with the version of the files in its
     * path: /assets/js/app.js becomes /assets/v1766327400/js/app.js (Nginx serves the file without
     * the version). A module's own imports are relative, so they carry the same version, and a
     * browser that kept older copies never runs them against a newer page. Browsers and a CDN may
     * keep files for hours whatever the server asks (Cloudflare's default is four), so the address
     * must change. Other paths are returned as they are.
     */
    function asset(string $path): string
    {
        return str_starts_with($path, '/assets/') ? '/assets/v' . asset_version() . substr($path, 7) : $path;
    }
}

if (! function_exists('asset_version')) {
    /**
     * The time the newest script or stylesheet changed: it changes whenever any of them does, and
     * at every deployment that writes them anew. Read once per request.
     *
     * @param string|null $root the folder holding js/ and css/; public/assets/ when null
     */
    function asset_version(?string $root = null): int
    {
        static $known = [];

        $root ??= FCPATH . 'assets';

        if (isset($known[$root])) {
            return $known[$root];
        }

        $newest = 0;

        foreach (['js', 'css'] as $folder) {
            if (! is_dir($root . DIRECTORY_SEPARATOR . $folder)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . $folder, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $newest = max($newest, (int) $file->getMTime());
            }
        }

        return $known[$root] = $newest;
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
