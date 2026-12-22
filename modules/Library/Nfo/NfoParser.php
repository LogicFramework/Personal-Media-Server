<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

use SimpleXMLElement;

/**
 * Reads the NFO files Kodi, Jellyfin, Emby, tinyMediaManager, Radarr and Sonarr
 * leave next to media: a <movie>, <tvshow> or one or more <episodedetails>
 * documents, the address of a record ("URL NFO"), or both. Pure: no I/O.
 *
 * Hardened (docs/SECURITY.md): a size limit, no document type and so no entity is
 * ever expanded, no network access.
 */
final class NfoParser
{
    public const MAX_BYTES = 1_048_576;

    private const MAX_TITLE = 500;

    private const MAX_PLOT = 4000;

    /** A certification list of many countries fits. */
    private const MAX_RATING = 1000;

    /** Larger numbers are mistakes, as in CatalogLinker. */
    private const MAX_NUMBER = 100_000;

    /** A file holding more episodes than this is not believed. */
    private const MAX_EPISODES = 24;

    private const MAX_ID = 1_000_000_000;

    private const ROOT = '/<(movie|tvshow|episodedetails)(?=[\s>\/])/';

    private const END = '/<\/(?:movie|tvshow|episodedetails)\s*>/';

    /**
     * @throws NfoException
     */
    public function parse(string $content): NfoInfo
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new NfoException(NfoException::TOO_LARGE);
        }

        $content = str_replace("\0", '', $this->utf8($content));

        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $content) === 1) {
            throw new NfoException(NfoException::DTD);
        }

        $links = $this->links($content);
        $xml   = $this->document($content);

        if ($xml === null) {
            if ($links === []) {
                throw new NfoException(NfoException::NOT_NFO);
            }

            $kind = match (true) {
                ($links['tmdbKind'] ?? null) === 'movie'                    => NfoKind::Movie,
                isset($links['tmdbKind']) || isset($links['tvdb']) => NfoKind::Show,
                default                                                       => NfoKind::Link,
            };

            return new NfoInfo($kind, $links['tmdb'] ?? null, $links['imdb'] ?? null, $links['tvdb'] ?? null);
        }

        [$kind, $root, $episodes] = $xml;
        $ids                      = $this->ids($root, $kind);

        return new NfoInfo(
            $kind,
            $ids['tmdb'] ?? $links['tmdb'] ?? null,
            $ids['imdb'] ?? $links['imdb'] ?? null,
            $ids['tvdb'] ?? $links['tvdb'] ?? null,
            $this->text($root->title, self::MAX_TITLE),
            $this->text($root->originaltitle, self::MAX_TITLE),
            $this->year($root),
            $this->text($root->plot, self::MAX_PLOT, true) ?? $this->text($root->outline, self::MAX_PLOT, true),
            $episodes,
            // An episode counts with its show.
            $kind === NfoKind::Episode ? null : $this->text($root->mpaa, self::MAX_RATING) ?? $this->text($root->certification, self::MAX_RATING),
        );
    }

    /** Text as UTF-8: a byte order mark goes, UTF-16 and Windows-1252 are converted. */
    private function utf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (str_starts_with($content, "\xFF\xFE")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($content, "\xFE\xFF")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    /**
     * The document, from its first root element to the end of its last one: text
     * around it (an address, a signature) is left out, and several concatenated
     * <episodedetails> documents, each perhaps with its own declaration, or a
     * wrapper around them, are read as one.
     *
     * @return array{NfoKind, SimpleXMLElement, list<NfoEpisode>}|null
     */
    private function document(string $content): ?array
    {
        if (
            preg_match(self::ROOT, $content, $start, PREG_OFFSET_CAPTURE) !== 1
            || preg_match_all(self::END, $content, $ends, PREG_OFFSET_CAPTURE) < 1
        ) {
            return null;
        }

        $last  = $ends[0][count($ends[0]) - 1];
        $from  = $start[0][1];
        $until = $last[1] + strlen($last[0]);

        if ($until <= $from) {
            return null;
        }

        $body     = (string) preg_replace('/<\?xml[^>]*\?>/', '', substr($content, $from, $until - $from));
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET: nothing is fetched; without LIBXML_NOENT and LIBXML_DTDLOAD no entity is loaded.
            $wrapper = simplexml_load_string('<nfo>' . $body . '</nfo>', SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($wrapper === false) {
            return null;
        }

        foreach (['movie' => NfoKind::Movie, 'tvshow' => NfoKind::Show] as $name => $kind) {
            if (isset($wrapper->{$name}[0])) {
                return [$kind, $wrapper->{$name}[0], []];
            }
        }

        $found = $wrapper->xpath('//episodedetails');

        if (! is_array($found) || $found === []) {
            return null;
        }

        $episodes = [];

        foreach (array_slice($found, 0, self::MAX_EPISODES) as $episode) {
            $episodes[] = new NfoEpisode(
                $this->number($episode->season),
                $this->number($episode->episode),
                $this->text($episode->title, self::MAX_TITLE),
            );
        }

        return [NfoKind::Episode, $found[0], $episodes];
    }

    /**
     * The record numbers, most explicit first: <uniqueid type="…"> (the default
     * one of a type before others), then the older <tmdbid>, <imdbid>, <tvdbid>,
     * then <id>, which tools fill with an IMDb id or, for shows, a TVDB number.
     *
     * @return array{tmdb?: int, imdb?: string, tvdb?: int}
     */
    private function ids(SimpleXMLElement $root, NfoKind $kind): array
    {
        $ids = [];

        foreach ([true, false] as $default) {
            foreach ($root->uniqueid as $unique) {
                if ((strtolower(trim((string) $unique['default'])) === 'true') !== $default) {
                    continue;
                }

                $type = strtolower(trim((string) $unique['type']));
                $type = $type === 'themoviedb' ? 'tmdb' : $type;

                if (in_array($type, ['tmdb', 'imdb', 'tvdb'], true) && ! isset($ids[$type])) {
                    $value = $this->id($type, (string) $unique);

                    if ($value !== null) {
                        $ids[$type] = $value;
                    }
                }
            }
        }

        foreach (['tmdb' => ['tmdbid'], 'imdb' => ['imdbid', 'imdb_id'], 'tvdb' => ['tvdbid']] as $type => $tags) {
            foreach ($tags as $tag) {
                $value = isset($ids[$type]) ? null : $this->id($type, (string) $root->{$tag});

                if ($value !== null) {
                    $ids[$type] = $value;
                }
            }
        }

        $id = trim((string) $root->id);

        if (! isset($ids['imdb']) && ($imdb = $this->id('imdb', $id)) !== null) {
            $ids['imdb'] = $imdb;
        } elseif ($kind === NfoKind::Show && ! isset($ids['tvdb']) && ($tvdb = $this->id('tvdb', $id)) !== null) {
            $ids['tvdb'] = $tvdb;
        }

        /** @var array{tmdb?: int, imdb?: string, tvdb?: int} */
        return $ids;
    }

    private function id(string $type, string $value): int|string|null
    {
        $value = trim($value);

        if ($type === 'imdb') {
            return preg_match('/^tt\d{5,12}$/D', $value) === 1 ? $value : null;
        }

        return preg_match('/^\d{1,10}$/D', $value) === 1 && (int) $value > 0 && (int) $value < self::MAX_ID ? (int) $value : null;
    }

    /**
     * Record addresses anywhere in the text, as Kodi reads a "URL NFO".
     *
     * @return array{tmdb?: int, tmdbKind?: string, imdb?: string, tvdb?: int}
     */
    private function links(string $content): array
    {
        $links = [];

        if (preg_match('~themoviedb\.org/(movie|tv)/(\d{1,10})(?!\d)~i', $content, $found) === 1 && ($id = $this->id('tmdb', $found[2])) !== null) {
            $links['tmdb']     = $id;
            $links['tmdbKind'] = strtolower($found[1]);
        }

        if (preg_match('~imdb\.com/(?:[a-z]{2}/)?title/(tt\d{5,12})(?!\d)~i', $content, $found) === 1) {
            $links['imdb'] = $found[1];
        }

        if (
            preg_match('~thetvdb\.com/(?:\S*?[?&](?:id|seriesid)=|dereferrer/series/)(\d{1,10})(?!\d)~i', $content, $found) === 1
            && ($id = $this->id('tvdb', $found[1])) !== null
        ) {
            $links['tvdb'] = $id;
        }

        /** @var array{tmdb?: int, tmdbKind?: string, imdb?: string, tvdb?: int} */
        return $links;
    }

    private function year(SimpleXMLElement $root): ?int
    {
        foreach (['year', 'premiered', 'aired', 'releasedate'] as $tag) {
            if (preg_match('/^\s*(\d{4})(?:\D|$)/', (string) $root->{$tag}, $found) === 1) {
                $year = (int) $found[1];

                if ($year >= 1870 && $year <= 2200) {
                    return $year;
                }
            }
        }

        return null;
    }

    private function number(?SimpleXMLElement $element): ?int
    {
        $value = trim((string) $element);

        return preg_match('/^\d{1,6}$/D', $value) === 1 && (int) $value <= self::MAX_NUMBER ? (int) $value : null;
    }

    /** @param bool $lines keep line breaks (a plot's paragraphs) */
    private function text(?SimpleXMLElement $element, int $limit, bool $lines = false): ?string
    {
        $text = (string) $element;
        $text = $lines
            ? (string) preg_replace(['/\r\n?/', '/[^\S\n]+/u', '/\n{3,}/'], ["\n", ' ', "\n\n"], $text)
            : (string) preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        return $text === '' ? null : mb_substr($text, 0, $limit);
    }
}
