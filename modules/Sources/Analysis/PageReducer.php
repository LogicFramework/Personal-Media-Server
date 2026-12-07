<?php

declare(strict_types=1);

namespace Modules\Sources\Analysis;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Reduces a page before any of it can reach a model (EXTERNAL-SOURCES §5): scripts,
 * styles, comments, forms, hidden inputs, frames, tracking attributes and query
 * strings go; text is shortened; structure, classes, identifiers and a few
 * repeated samples stay. What is left is still untrusted data, only smaller and
 * with the places where instructions usually hide taken out.
 */
final class PageReducer
{
    private const REMOVE = ['head', 'script', 'style', 'noscript', 'template', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math', 'canvas', 'audio', 'video', 'source', 'track', 'form', 'select', 'textarea', 'button', 'link', 'meta', 'base', 'img', 'picture', 'dialog'];

    /** Attributes that describe content or structure; every other attribute is dropped. */
    private const KEEP = ['class', 'id', 'href', 'datetime', 'rel', 'data-season', 'data-episode', 'data-date', 'data-year'];

    /** Query parameters that paginate; any other parameter may carry a session or a secret. */
    private const PAGING = ['page', 'paged', 'p', 'pg'];

    public function __construct(
        private readonly int $maxText = 80,
        private readonly int $maxBytes = 60_000,
    ) {
    }

    /**
     * @return string the reduced body, as HTML
     */
    public function reduce(string $html): string
    {
        foreach ([6, 4, 3, 2, 1] as $samples) {
            $reduced = $this->once($html, $samples);

            if (strlen($reduced) <= $this->maxBytes) {
                return $reduced;
            }
        }

        // Still too large: cut at a tag boundary rather than send more than the ceiling.
        $cut = substr($reduced, 0, $this->maxBytes);

        return substr($cut, 0, (int) strrpos($cut, '<'));
    }

    /**
     * A hash of the page's shape (tags and classes, not text) that changes when the
     * layout does. Used later to notice that a source was redesigned.
     */
    public function fingerprint(string $reducedHtml): string
    {
        $dom = $this->load($reducedHtml);
        $set = [];

        foreach ((new DOMXPath($dom))->query('//*') ?: [] as $node) {
            if ($node instanceof DOMElement && ! in_array($node->tagName, ['html', 'body'], true)) {
                $classes = preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
                sort($classes);
                $set[$node->tagName . '.' . implode('.', array_filter($classes))] = true;
            }
        }

        ksort($set);

        return hash('sha256', implode("\n", array_keys($set)));
    }

    private function once(string $html, int $samples): string
    {
        $dom   = $this->load($html);
        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//comment() | //processing-instruction()') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach (iterator_to_array($xpath->query('//*') ?: []) as $node) {
            if ($node instanceof DOMElement && $node->parentNode !== null && $this->removable($node)) {
                $node->parentNode->removeChild($node);
            }
        }

        foreach ($xpath->query('//*') ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $this->attributes($node);
            }
        }

        foreach ($xpath->query('//text()') ?: [] as $text) {
            if ($text instanceof DOMText) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $text->data));

                if ($value === '') {
                    $text->parentNode?->removeChild($text);
                } else {
                    $text->data = mb_strlen($value) > $this->maxText ? mb_substr($value, 0, $this->maxText) . '…' : $value;
                }
            }
        }

        $body = $dom->getElementsByTagName('body')->item(0);

        if ($body === null) {
            return '';
        }

        $this->thin($body, $samples);

        $out = '';

        foreach ($body->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim((string) preg_replace('/>\s+</', '><', $out));
    }

    private function load(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        return $dom;
    }

    private function removable(DOMElement $node): bool
    {
        if (in_array(strtolower($node->tagName), self::REMOVE, true)) {
            return true;
        }

        return strtolower($node->tagName) === 'input'
            || $node->hasAttribute('hidden')
            || $node->getAttribute('aria-hidden') === 'true'
            || preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i', $node->getAttribute('style')) === 1;
    }

    private function attributes(DOMElement $node): void
    {
        foreach (iterator_to_array($node->attributes ?? []) as $attribute) {
            $name  = strtolower($attribute->nodeName);
            $value = $this->attributeValue($name, (string) $attribute->nodeValue);

            if (! in_array($name, self::KEEP, true) || $value === null) {
                $node->removeAttribute($attribute->nodeName);
            } else {
                $node->setAttribute($attribute->nodeName, $value);
            }
        }
    }

    /**
     * Attributes are structure, not prose: classes, ids and relations keep only
     * name-like tokens, dates and numbers keep only their characters, and any other
     * value (a sentence in a class, say) is dropped.
     */
    private function attributeValue(string $name, string $value): ?string
    {
        $value = trim($value);

        return match ($name) {
            'href'                                                => $this->address($value),
            'class', 'rel'                                        => $this->tokens($value, 8),
            'id'                                                  => $this->tokens($value, 1),
            'datetime'                                            => preg_match('/^[0-9TZ:+.\- ]{1,40}$/', $value) === 1 ? $value : null,
            'data-season', 'data-episode', 'data-date', 'data-year' => preg_match('/^[0-9A-Za-z-]{1,20}$/', $value) === 1 ? $value : null,
            default                                               => null,
        };
    }

    private function tokens(string $value, int $max): ?string
    {
        $tokens = array_filter(preg_split('/\s+/', $value) ?: [], static fn (string $t): bool => preg_match('/^[A-Za-z0-9_:-]{1,40}$/', $t) === 1);

        return $tokens === [] ? null : implode(' ', array_slice($tokens, 0, $max));
    }

    /** An address without its fragment and without query parameters other than paging; never a script. */
    private function address(string $href): string
    {
        $href = trim($href);

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) === 1 && preg_match('#^https?:#i', $href) !== 1) {
            return '';
        }

        [$path, $query] = array_pad(explode('?', explode('#', $href, 2)[0], 2), 2, '');
        $kept           = [];

        foreach (explode('&', $query) as $pair) {
            $name = explode('=', $pair, 2)[0];

            if (in_array(strtolower($name), self::PAGING, true) && preg_match('/^[a-z]+=\d{1,4}$/i', $pair) === 1) {
                $kept[] = $pair;
            }
        }

        return mb_substr($path . ($kept === [] ? '' : '?' . implode('&', $kept)), 0, 200);
    }

    /** Keeps the first few of each run of similar siblings (same tag and classes), everywhere. */
    private function thin(DOMNode $node, int $samples): void
    {
        $seen = [];

        foreach (iterator_to_array($node->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $signature = $child->tagName . '.' . $child->getAttribute('class');
            $seen[$signature] = ($seen[$signature] ?? 0) + 1;

            if ($seen[$signature] > $samples) {
                $node->removeChild($child);

                continue;
            }

            $this->thin($child, $samples);
        }
    }
}
