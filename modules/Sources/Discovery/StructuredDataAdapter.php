<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use DOMDocument;
use DOMXPath;
use Modules\Sources\Fetch\Fetcher;

/**
 * JSON-LD on the source's front page: `Movie`, `TVSeries`, `TVSeason` and
 * `TVEpisode`, also inside `@graph` and `ItemList`. Microdata, Open Graph and
 * sitemaps are not read yet.
 */
final class StructuredDataAdapter extends FetchingAdapter
{
    private const KINDS = [
        'Movie'     => ExternalItem::MOVIE,
        'TVSeries'  => ExternalItem::SHOW,
        'TVSeason'  => ExternalItem::SEASON,
        'TVEpisode' => ExternalItem::EPISODE,
    ];

    private const MAX_ITEMS = 200;

    public function method(): string
    {
        return 'structured';
    }

    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array
    {
        $page = $this->page($fetcher, $source, $source->baseUrl);

        if ($page === null || ! str_contains($page->contentType, 'html')) {
            return null;
        }

        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $page->body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        $nodes = [];

        foreach ((new DOMXPath($dom))->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $data = json_decode((string) $script->textContent, true, 12);

            if (is_array($data)) {
                array_push($nodes, ...$this->flatten($data));
            }
        }

        $items = [];

        foreach ($nodes as $node) {
            $item = $this->item($node, $page->url);

            if ($item !== null && count($items) < self::MAX_ITEMS) {
                $items[] = $item;
            }
        }

        return $items === [] ? null : $items;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private function flatten(array $data): array
    {
        if (array_is_list($data)) {
            return array_merge([], ...array_map(fn ($entry): array => is_array($entry) ? $this->flatten($entry) : [], $data));
        }

        $nodes = [$data];

        foreach (['@graph', 'itemListElement', 'item', 'hasPart'] as $key) {
            if (isset($data[$key]) && is_array($data[$key]) && count($nodes) < 1000) {
                array_push($nodes, ...$this->flatten($data[$key]));
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function item(array $node, string $pageUrl): ?ExternalItem
    {
        $type = $node['@type'] ?? null;
        $type = is_array($type) ? ($type[0] ?? null) : $type;
        $kind = is_string($type) ? (self::KINDS[$type] ?? null) : null;
        $url  = $node['url'] ?? ($node['@id'] ?? null);

        if ($kind === null || ! is_string($url) || ! is_string($node['name'] ?? null)) {
            return null;
        }

        $season  = $this->number($node['partOfSeason']['seasonNumber'] ?? $node['seasonNumber'] ?? null);
        $episode = $this->number($node['episodeNumber'] ?? null);
        $name    = $node['name'];

        if ($kind === ExternalItem::EPISODE) {
            // An episode is matched by its show: the item carries the show's name.
            $show = $node['partOfSeries']['name'] ?? $node['partOfSeason']['partOfSeries']['name'] ?? null;
            $name = is_string($show) ? $show : $name;
        }

        return new ExternalItem(
            $kind,
            $name,
            self::resolve($pageUrl, $url),
            $kind === ExternalItem::SEASON ? $this->number($node['seasonNumber'] ?? null) : $season,
            $episode,
            self::date($node['datePublished'] ?? $node['uploadDate'] ?? $node['dateCreated'] ?? null),
        );
    }

    private function number(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
