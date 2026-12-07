<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use InvalidArgumentException;

/**
 * A restricted CSS subset translated to XPath (EXTERNAL-SOURCES §5). Allowed:
 * tag names and `*`, `.class`, `#id`, `[attr]`, `[attr=v]`, `[attr~=v]`, `[attr^=v]`,
 * `[attr$=v]`, `[attr*=v]`, `:first-child`, `:last-child`, `:nth-child(n)`, and the
 * descendant (space) and child (`>`) combinators. Values are plain words without
 * quotes, so they can only ever be string literals. No XPath is accepted as input.
 */
final class CssToXPath
{
    public const MAX_LENGTH = 200;

    private const NAME = '[A-Za-z_][A-Za-z0-9_-]*';

    private const VALUE = '[A-Za-z0-9_:.\/#-]{1,100}';

    /**
     * @param bool $relative true for a selector evaluated inside an item node
     *
     * @throws InvalidArgumentException
     */
    public function translate(string $css, bool $relative): string
    {
        $css = trim($css);

        if ($css === '' || strlen($css) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The selector is empty or too long.');
        }

        $xpath = $relative ? '.' : '';

        foreach ($this->compounds($css) as [$combinator, $compound]) {
            $xpath .= ($combinator === '>' ? '/' : '//') . $this->compound($compound);
        }

        return $xpath;
    }

    /**
     * @return list<array{0: string, 1: string}> combinator before each compound, and the compound
     */
    private function compounds(string $css): array
    {
        $css   = (string) preg_replace('/\s*>\s*/', ' > ', $css);
        $parts = preg_split('/ +/', $css) ?: [];
        $out   = [];
        $next  = ' ';

        foreach ($parts as $part) {
            if ($part === '>') {
                $next = '>';

                continue;
            }

            $out[] = [$next, $part];
            $next  = ' ';
        }

        if ($out === [] || $next === '>') {
            throw new InvalidArgumentException('The selector ends with a combinator.');
        }

        return $out;
    }

    private function compound(string $text): string
    {
        $tag = '*';
        $rest = $text;

        if (preg_match('/^(\*|' . self::NAME . ')/', $rest, $m) === 1) {
            $tag  = $m[1];
            $rest = substr($rest, strlen($m[0]));
        }

        $predicates = '';

        while ($rest !== '') {
            if (preg_match('/^\.(' . self::NAME . ')/', $rest, $m) === 1) {
                $predicates .= "[contains(concat(' ', normalize-space(@class), ' '), ' {$m[1]} ')]";
            } elseif (preg_match('/^#(' . self::NAME . ')/', $rest, $m) === 1) {
                $predicates .= "[@id='{$m[1]}']";
            } elseif (preg_match('/^\[(' . self::NAME . ')(?:([~^$*]?=)(' . self::VALUE . '))?\]/', $rest, $m) === 1) {
                $predicates .= $this->attribute($m[1], $m[2] ?? '', $m[3] ?? '');
            } elseif (preg_match('/^:first-child/', $rest, $m) === 1) {
                $predicates .= '[count(preceding-sibling::*) = 0]';
            } elseif (preg_match('/^:last-child/', $rest, $m) === 1) {
                $predicates .= '[not(following-sibling::*)]';
            } elseif (preg_match('/^:nth-child\(([1-9][0-9]?)\)/', $rest, $m) === 1) {
                $predicates .= '[count(preceding-sibling::*) = ' . ((int) $m[1] - 1) . ']';
            } else {
                throw new InvalidArgumentException("Not allowed in a selector: {$rest}");
            }

            $rest = substr($rest, strlen($m[0]));
        }

        if ($tag === '*' && $predicates === '' && $text !== '*') {
            throw new InvalidArgumentException("Not a selector: {$text}");
        }

        return $tag . $predicates;
    }

    private function attribute(string $name, string $operator, string $value): string
    {
        return match ($operator) {
            ''  => "[@{$name}]",
            '=' => "[@{$name}='{$value}']",
            '~=' => "[contains(concat(' ', normalize-space(@{$name}), ' '), ' {$value} ')]",
            '^=' => "[starts-with(@{$name}, '{$value}')]",
            '$=' => "[substring(@{$name}, string-length(@{$name}) - " . (strlen($value) - 1) . ") = '{$value}']",
            default => "[contains(@{$name}, '{$value}')]",
        };
    }
}
