<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * UI text belongs in language files (NFR-08). Error pages come from the framework.
 *
 * @internal
 */
final class UiStringsTest extends CIUnitTestCase
{
    public function testViewsContainNoLiteralText(): void
    {
        $views = [
            ...glob(APPPATH . 'Views/*.php'),
            ...glob(APPPATH . 'Views/*/*.php'),
            ...glob(ROOTPATH . 'modules/*/Views/*.php'),
            ...glob(ROOTPATH . 'modules/*/Views/*/*.php'),
        ];
        $this->assertNotEmpty($views);

        foreach ($views as $view) {
            $html = '';

            foreach (token_get_all((string) file_get_contents($view)) as $token) {
                if (is_array($token) && $token[0] === T_INLINE_HTML) {
                    $html .= $token[1];
                } elseif (is_array($token) && $token[0] === T_CLOSE_TAG) {
                    $html .= ' ';
                }
            }

            // Attribute values that people read, and text between tags.
            preg_match_all('/\s(?:alt|title|placeholder|aria-label)="([^"]*\p{L}[^"]*)"/u', $html, $attributes);
            // An example address is not text to translate.
            $attributes[1] = array_values(array_filter($attributes[1], static fn (string $value): bool => preg_match('#^https?://\S+$#', $value) !== 1));
            // A command to type is not text to translate.
            $html = (string) preg_replace('#<code\b[^>]*>[^<]*</code>#i', ' ', $html);
            $text = preg_replace(['/<!doctype[^>]*>/i', '/<(?:[^>"]|"[^"]*")*>/', '/&#?\w+;/'], ' ', $html);
            preg_match_all('/\p{L}{2,}/u', (string) $text, $words);

            $this->assertSame([], [...$attributes[1], ...$words[0]], $view);
        }
    }
}
