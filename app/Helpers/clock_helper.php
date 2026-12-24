<?php

declare(strict_types=1);

/*
 * Times are stored and computed in UTC. A page marks each one with these, and
 * public/assets/js/local-time.js rewrites it in the viewer's own time zone.
 * Without JavaScript the UTC time stays, and says so.
 */

if (! function_exists('local_time')) {
    /**
     * @param int|string $when  Unix time, or text in UTC unless it names a zone
     * @param string     $style numeric, long, short or time (see local-time.js)
     *
     * @return string safe HTML
     */
    function local_time(int|string $when, string $style = 'numeric'): string
    {
        $utc  = new DateTimeZone('UTC');
        $time = (is_int($when) ? new DateTimeImmutable('@' . $when) : new DateTimeImmutable($when, $utc))->setTimezone($utc);

        return sprintf(
            '<time datetime="%s" data-local="%s" dir="ltr">%s UTC</time>',
            $time->format('Y-m-d\TH:i:s\Z'),
            esc($style, 'attr'),
            $time->format($style === 'time' ? 'H:i' : 'Y-m-d H:i'),
        );
    }
}

if (! function_exists('lang_time')) {
    /**
     * A translated line whose only parameter is a time.
     *
     * @return string safe HTML
     */
    function lang_time(string $key, int|string $when, string $style = 'numeric'): string
    {
        // Stands for the time while the line is escaped.
        return str_replace("\u{FFFC}", local_time($when, $style), esc(lang($key, ["\u{FFFC}"])));
    }
}
