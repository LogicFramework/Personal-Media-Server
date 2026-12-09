<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Modules\Sources\Fetch\Fetcher;

/**
 * The pages an administrator listed for a show (its own page, with a link to each episode):
 * only those pages are read, never the rest of the site. A link whose last path segment names
 * a show and an episode ("show-name-episodul-12", "show-name-s02e05") is an episode; other
 * links are ignored. Nothing here asks an AI; when the layout offers no such links, the rules
 * adapter is the next in the chain.
 */
final class PageLinksAdapter extends FetchingAdapter
{
    /** @var array<string, string> page address => the show's title, from the pages read last */
    private array $titles = [];

    private const MAX_PAGES = 20;
    private const MAX_LINKS = 2000;

    /**
     * Recorded as "structured": the stored method has a fixed list, and links in a page, like
     * data in it, are not one of the sources a download may trust without approval.
     */
    public function method(): string
    {
        return 'structured';
    }

    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array
    {
        $urls = [];

        foreach ($source->rulePages as $list) {
            $urls = [...$urls, ...$list];
        }

        if ($urls === []) {
            return null;
        }

        $items = [];

        foreach (array_slice(array_values(array_unique($urls)), 0, self::MAX_PAGES) as $url) {
            $result = $this->page($fetcher, $source, $url);

            if ($result !== null && str_contains($result->contentType, 'html')) {
                $items = [...$items, ...$this->episodes($result->body, $url)];

                if (($title = self::title($result->body)) !== null) {
                    $this->titles[$url] = $title;
                }
            }
        }

        return $items === [] ? null : array_slice($items, 0, self::MAX_LINKS);
    }

    /** @return array<string, string> the title of each page read, by address */
    public function titles(): array
    {
        return $this->titles;
    }

    /**
     * The show's title as the page gives it: the first heading, else the title of the page
     * without what follows a separator (the site's name usually does).
     */
    public static function title(string $html): ?string
    {
        $text = static fn (string $v): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        if (preg_match('#<h1[^>]*>(.*?)</h1>#is', $html, $m) === 1 && ($t = $text($m[1])) !== '') {
            return mb_substr($t, 0, 80);
        }

        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) === 1) {
            $t = trim((string) (preg_split('/\s+[|\x{2013}\x{2014}-]\s+/u', $text($m[1]))[0] ?? ''));

            return $t === '' ? null : mb_substr($t, 0, 80);
        }

        return null;
    }

    /**
     * @return list<ExternalItem>
     */
    private function episodes(string $html, string $pageUrl): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $host  = strtolower((string) parse_url($pageUrl, PHP_URL_HOST));
        $items = [];
        $seen  = [];

        foreach ((new DOMXPath($document))->query('//a[@href]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }

            $href = self::resolve($pageUrl, $link->getAttribute('href'));
            $href = (string) preg_replace('/#.*$/', '', $href);

            if (isset($seen[$href]) || strtolower((string) parse_url($href, PHP_URL_HOST)) !== $host) {
                continue;
            }

            $parsed = self::fromAddress($href);

            if ($parsed !== null) {
                $seen[$href] = true;
                $items[]     = new ExternalItem(ExternalItem::EPISODE, $parsed['name'], $href, $parsed['season'], $parsed['episode']);
            }
        }

        return $items;
    }

    /**
     * The show and the episode an address names, or null for a page that is not an episode.
     *
     * @return array{name: string, season: int, episode: int}|null
     */
    public static function fromAddress(string $url): ?array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $slug = strtolower(rawurldecode(basename(rtrim($path, '/'))));

        if (
            preg_match('/^(?<name>.+?)-s(?<s>\d{1,2})e(?<e>\d{1,3})(?:-|$)/', $slug, $m) !== 1
            && preg_match('/^(?<name>.+?)-(?:(?:sezonul|season)-(?<s>\d{1,2})-)?(?:episodul|episod|episode|ep)-(?<e>\d{1,3})(?:-|$)/', $slug, $m) !== 1
        ) {
            return null;
        }

        $name = trim(mb_convert_case(str_replace('-', ' ', $m['name']), MB_CASE_TITLE, 'UTF-8'));

        if ($name === '' || mb_strlen($name) > 200) {
            return null;
        }

        $season = $m['s'];

        return ['name' => $name, 'season' => $season === '' ? 1 : (int) $season, 'episode' => (int) $m['e']];
    }
}
