<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * robots.txt as a crawler reads it (RFC 9309): the group of the most specific
 * matching user agent, else `*`; the longest matching rule wins and Allow wins a
 * tie; `*` and a trailing `$` are the only wildcards. Crawl-delay is in seconds.
 */
final class Robots
{
    /**
     * @param list<array{allow: bool, pattern: string}> $rules
     */
    private function __construct(
        private readonly array $rules,
        public readonly int $crawlDelay,
    ) {
    }

    public static function allowAll(): self
    {
        return new self([], 0);
    }

    public static function parse(string $text, string $agent): self
    {
        $agent  = strtolower($agent);
        $groups = [];
        $inRules = false;
        $current = -1;

        foreach (preg_split('/\r\n|\r|\n/', substr($text, 0, 524_288)) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);

            if (! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key           = strtolower($key);

            if ($key === 'user-agent') {
                if ($inRules || $current < 0) {
                    $groups[++$current] = ['agents' => [], 'rules' => [], 'delay' => 0];
                    $inRules            = false;
                }

                $groups[$current]['agents'][] = strtolower($value);
            } elseif ($current >= 0 && in_array($key, ['allow', 'disallow'], true)) {
                $inRules = true;

                if ($value !== '') {
                    $groups[$current]['rules'][] = ['allow' => $key === 'allow', 'pattern' => $value];
                }
            } elseif ($current >= 0 && $key === 'crawl-delay' && is_numeric($value)) {
                $inRules                  = true;
                $groups[$current]['delay'] = (int) min(86_400, max(0, (float) $value));
            }
        }

        $specific = null;
        $star     = null;

        foreach ($groups as $group) {
            foreach ($group['agents'] as $name) {
                if ($name === '*') {
                    $star ??= $group;
                } elseif ($name !== '' && str_contains($agent, $name)) {
                    $specific ??= $group;
                }
            }
        }

        $best = $specific ?? $star;

        return $best === null ? self::allowAll() : new self($best['rules'], $best['delay']);
    }

    public function allows(string $path): bool
    {
        $match = null;

        foreach ($this->rules as $rule) {
            if (! $this->matches($rule['pattern'], $path)) {
                continue;
            }

            $length = strlen($rule['pattern']);

            if ($match === null || $length > $match[0] || ($length === $match[0] && $rule['allow'])) {
                $match = [$length, $rule['allow']];
            }
        }

        return $match === null || $match[1];
    }

    private function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $pattern  = $anchored ? substr($pattern, 0, -1) : $pattern;
        $regex    = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . ($anchored ? '$' : '') . '#';

        return preg_match($regex, $path) === 1;
    }
}
