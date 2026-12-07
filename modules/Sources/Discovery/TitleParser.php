<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

/**
 * Reads what a post or entry title says about itself: "Show Name S02E05 …" and
 * "Show Name Season 2 Episode 5" are episodes, anything else is taken as a movie.
 * A guess from text, kept apart from the fetching; matching to the library is
 * checked later and uncertain results go to review.
 */
final class TitleParser
{
    /**
     * @return array{kind: string, name: string, season: ?int, episode: ?int}
     */
    public static function parse(string $title): array
    {
        $title = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        if (
            preg_match('/^(?<name>.+?)[\s._-]+S(?<s>\d{1,2})[\s._-]*E(?<e>\d{1,3})\b/iu', $title, $m) === 1
            || preg_match('/^(?<name>.+?)[\s._-]+(?<s>\d{1,2})x(?<e>\d{1,3})\b/iu', $title, $m) === 1
            || preg_match('/^(?<name>.+?)[\s._-]+Season[\s._-]*(?<s>\d{1,2})[\s,._-]+Episode[\s._-]*(?<e>\d{1,3})\b/iu', $title, $m) === 1
        ) {
            return ['kind' => ExternalItem::EPISODE, 'name' => (string) preg_replace('/[\s._\x{2013}\x{2014}-]+$/u', '', $m['name']), 'season' => (int) $m['s'], 'episode' => (int) $m['e']];
        }

        return ['kind' => ExternalItem::MOVIE, 'name' => $title, 'season' => null, 'episode' => null];
    }
}
