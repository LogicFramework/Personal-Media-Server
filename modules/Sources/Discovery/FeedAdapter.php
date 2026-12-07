<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Modules\Sources\Fetch\Fetcher;

/**
 * RSS 2.0 and Atom: the feeds the administrator configured, else those the
 * source's front page announces with `<link rel="alternate">`. Documents with a
 * DOCTYPE or entities are refused, nothing is loaded from the network, and
 * enclosure addresses are only recorded (a download is a separate, authorized step).
 */
final class FeedAdapter extends FetchingAdapter
{
    private const MAX_FEEDS = 3;

    private const MAX_ITEMS = 200;

    public function method(): string
    {
        return 'feed';
    }

    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array
    {
        $urls = $source->feedUrls !== [] ? $source->feedUrls : $this->announced($fetcher, $source);
        $items = null;

        foreach (array_slice($urls, 0, self::MAX_FEEDS) as $url) {
            $result = $this->page($fetcher, $source, $url);

            if ($result === null) {
                continue;
            }

            $found = $this->parse($result->body, $url);

            if ($found !== null) {
                $items = [...($items ?? []), ...$found];
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function announced(Fetcher $fetcher, SourceEndpoint $source): array
    {
        $front = $this->page($fetcher, $source, $source->baseUrl);

        if ($front === null || ! str_contains($front->contentType, 'html')) {
            return [];
        }

        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $front->body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        $urls = [];

        foreach ((new DOMXPath($dom))->query('//link[@rel="alternate"][@href]') ?: [] as $link) {
            if ($link instanceof DOMElement && in_array(strtolower($link->getAttribute('type')), ['application/rss+xml', 'application/atom+xml'], true)) {
                $urls[] = self::resolve($front->url, $link->getAttribute('href'));
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return list<ExternalItem>|null null when the body is not a feed
     */
    private function parse(string $body, string $feedUrl): ?array
    {
        // Entities are how XML documents read files and blow up in size; a feed has no need of them.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', substr($body, 0, 65_536)) === 1 || stripos($body, '<!ENTITY') !== false) {
            return null;
        }

        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $ok  = $dom->loadXML($body, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        if (! $ok || $dom->documentElement === null) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[local-name()="item"] | //*[local-name()="entry"]');

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $items = [];

        foreach ($nodes as $node) {
            if (count($items) >= self::MAX_ITEMS || ! $node instanceof DOMElement) {
                break;
            }

            $item = $this->item($xpath, $node, $feedUrl);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function item(DOMXPath $xpath, DOMElement $node, string $feedUrl): ?ExternalItem
    {
        $title = $this->text($xpath, $node, self::named('title'));
        // RSS keeps the address in the element, Atom in its href.
        $link = $this->text($xpath, $node, self::named('link', '[not(@href)]'))
            ?? $this->attribute($xpath, $node, self::named('link', '[@rel="alternate" or not(@rel)]'), 'href');

        if ($title === null || $link === null) {
            return null;
        }

        $parsed    = TitleParser::parse($title);
        $enclosure = $this->attribute($xpath, $node, self::named('enclosure'), 'url')
            ?? $this->attribute($xpath, $node, self::named('link', '[@rel="enclosure"]'), 'href');
        $date = $this->text($xpath, $node, self::named('pubDate')) ?? $this->text($xpath, $node, self::named('published')) ?? $this->text($xpath, $node, self::named('updated'));

        return new ExternalItem(
            $parsed['kind'],
            $parsed['name'],
            self::resolve($feedUrl, $link),
            $parsed['season'],
            $parsed['episode'],
            self::date($date),
            $enclosure === null ? null : self::resolve($feedUrl, $enclosure),
            $this->text($xpath, $node, self::named('guid')) ?? $this->text($xpath, $node, self::named('id')),
        );
    }

    /** A child element by local name, whatever its namespace. */
    private static function named(string $name, string $condition = ''): string
    {
        return './*[local-name()="' . $name . '"]' . $condition;
    }

    private function text(DOMXPath $xpath, DOMElement $node, string $expression): ?string
    {
        $found = $xpath->query($expression, $node);
        $value = $found !== false && $found->length > 0 ? trim((string) $found->item(0)?->textContent) : '';

        return $value === '' ? null : $value;
    }

    private function attribute(DOMXPath $xpath, DOMElement $node, string $expression, string $attribute): ?string
    {
        $found = $xpath->query($expression, $node);
        $first = $found !== false ? $found->item(0) : null;
        $value = $first instanceof DOMElement ? trim($first->getAttribute($attribute)) : '';

        return $value === '' ? null : $value;
    }
}
