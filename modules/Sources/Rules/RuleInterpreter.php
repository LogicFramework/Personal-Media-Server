<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Modules\Sources\Discovery\ExternalItem;

/**
 * Runs a validated rule set on a page: select, take, parse. Nothing in a rule or
 * a page is executed; the page is parsed without network access, the rules only
 * choose elements and one of a fixed list of readers, and the work is bounded in
 * time and in items.
 */
final class RuleInterpreter
{
    public const MAX_ITEMS = 500;

    public function __construct(
        private readonly RuleSchema $schema = new RuleSchema(),
        private readonly CssToXPath $css = new CssToXPath(),
        private readonly float $timeLimitSeconds = 2.0,
    ) {
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @throws InvalidRules
     */
    public function extract(string $html, string $pageUrl, array $rules): Extraction
    {
        $this->schema->assertValid($rules);

        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        $xpath = new DOMXPath($dom);
        $kind  = RuleSchema::PAGE_TYPES[$rules['page_type']];
        $nodes = $xpath->query($this->css->translate($rules['item']['css'], false));
        $start = microtime(true);

        $items      = [];
        $filled     = array_fill_keys(array_keys($rules['fields']), 0);
        $unreadable = 0;
        $matched    = 0;

        foreach ($nodes === false ? [] : $nodes as $node) {
            if ($matched >= self::MAX_ITEMS || microtime(true) - $start > $this->timeLimitSeconds) {
                break;
            }

            $matched++;
            $values = [];

            foreach ($rules['fields'] as $name => $field) {
                $raw = $this->read($xpath, $node, $field);

                if ($raw === null) {
                    continue;
                }

                $value = $this->parse($name, $field, $raw, $pageUrl);

                if ($value === null) {
                    $unreadable++;

                    continue;
                }

                $values[$name] = $value;
                $filled[$name]++;
            }

            $item = $this->item($kind, $values);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return new Extraction($items, $matched, $filled, $unreadable, $this->next($xpath, $rules, $pageUrl));
    }

    /**
     * @param array<string, mixed> $field
     */
    private function read(DOMXPath $xpath, DOMNode $context, array $field): ?string
    {
        $found = $xpath->query($this->css->translate($field['css'], true), $context);
        $node  = $found !== false ? $found->item(0) : null;

        if (! $node instanceof DOMElement) {
            return null;
        }

        $take = $field['take'] ?? 'text';
        $text = $take === 'text' ? $node->textContent : $node->getAttribute(substr($take, 5));
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, 500);
    }

    /**
     * @param array<string, mixed> $field
     */
    private function parse(string $name, array $field, string $raw, string $pageUrl): string|int|\DateTimeImmutable|null
    {
        return match ($field['parse'] ?? RuleSchema::FIELDS[$name][0]) {
            'text'           => $raw,
            'season_number'  => FieldParsers::season($raw),
            'episode_number' => FieldParsers::episode($raw),
            'year'           => FieldParsers::year($raw),
            'date_iso'       => FieldParsers::dateIso($raw),
            'date_format'    => FieldParsers::dateFormat($raw, (string) $field['format']),
            'url'            => FieldParsers::url($raw, $pageUrl),
            default          => null,
        };
    }

    /**
     * @param array<string, string|int|\DateTimeImmutable> $values
     */
    private function item(string $kind, array $values): ?ExternalItem
    {
        $name = $values['name'] ?? $values['show_title'] ?? null;
        $url  = $values['canonical_url'] ?? null;

        if (! is_string($name) || ! is_string($url)) {
            return null;
        }

        return new ExternalItem(
            $kind,
            $name,
            $url,
            is_int($values['season_number'] ?? null) ? $values['season_number'] : null,
            is_int($values['episode_number'] ?? null) ? $values['episode_number'] : null,
            ($values['published_at'] ?? null) instanceof \DateTimeImmutable ? $values['published_at'] : null,
            is_string($values['enclosure_url'] ?? null) ? $values['enclosure_url'] : null,
        );
    }

    /**
     * @param array<string, mixed> $rules
     */
    private function next(DOMXPath $xpath, array $rules, string $pageUrl): ?string
    {
        if (! isset($rules['pagination'])) {
            return null;
        }

        $found = $xpath->query($this->css->translate($rules['pagination']['next']['css'], false));
        $node  = $found !== false ? $found->item(0) : null;

        return $node instanceof DOMElement ? FieldParsers::url($node->getAttribute('href'), $pageUrl) : null;
    }
}
