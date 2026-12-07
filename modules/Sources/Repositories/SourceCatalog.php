<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use InvalidArgumentException;
use Modules\Library\Repositories\Repository;
use Modules\Sources\Rules\RuleSchema;

/**
 * Sources as an administrator edits them. Every value is checked here; a refusal carries
 * the language key of its reason. Nothing here fetches anything or changes the
 * download authorization, which has its own method and its own screen.
 */
final class SourceCatalog extends Repository
{
    public const MIN_INTERVAL = 60;
    public const MAX_INTERVAL = 10_080;

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->rows(
            'SELECT s.id, s.name, s.base_url, s.enabled, s.status, s.last_scan_at, s.next_scan_at, s.scan_interval_minutes,
                    (SELECT count(*) FROM ' . $this->table('external_items') . ' i WHERE i.source_id = s.id) AS items
             FROM ' . $this->table('external_sources') . ' s ORDER BY s.name, s.id',
        );
    }

    /**
     * @param list<string> $hosts extra host names beside the one of the address
     *
     * @return int the new source's id; it starts disabled
     *
     * @throws InvalidArgumentException with a language key
     */
    public function create(string $name, string $baseUrl, array $hosts, int $interval, int $adminId): int
    {
        $name = $this->name($name);
        $host = $this->host($baseUrl);
        $all  = $this->hostList([$host, ...$hosts]);

        return (int) $this->row(
            'INSERT INTO ' . $this->table('external_sources') . ' (name, base_url, allowed_hosts, scan_interval_minutes, terms_confirmed_by, terms_confirmed_at) VALUES (?, ?, ?::jsonb, ?, ?, now()) RETURNING id',
            [$name, $baseUrl, json_encode($all, JSON_THROW_ON_ERROR), $this->interval($interval), $adminId],
        )['id'];
    }

    /**
     * @param list<string>                $hosts
     * @param list<string>                $feeds
     * @param array<string, list<string>> $pages page type => addresses
     *
     * @throws InvalidArgumentException with a language key
     */
    public function configure(int $id, string $name, bool $enabled, int $interval, array $hosts, array $feeds, array $pages, bool $aiAllowed, ?int $providerId, bool $autoActivate): void
    {
        $source = $this->row('SELECT base_url, method_config FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$id]);

        if ($source === null) {
            throw new InvalidArgumentException('Sources.error.unknown');
        }

        $allowed = $this->hostList([$this->host((string) $source['base_url']), ...$hosts]);

        foreach ([...$feeds, ...array_merge(...array_values($pages === [] ? [[]] : $pages))] as $url) {
            if (! in_array($this->host($url), $allowed, true)) {
                throw new InvalidArgumentException('Sources.error.addressHost');
            }
        }

        $config = is_array($decoded = json_decode((string) $source['method_config'], true)) ? $decoded : [];
        $config['feed_urls']  = array_values(array_unique($feeds));
        $config['rule_pages'] = array_map(static fn (array $urls): array => array_values(array_unique($urls)), $pages);

        $this->execute(
            'UPDATE ' . $this->table('external_sources') . ' SET name = ?, enabled = ?, scan_interval_minutes = ?, allowed_hosts = ?::jsonb, method_config = ?::jsonb, ai_allowed = ?, ai_provider_id = ?, auto_activate = ? WHERE id = ?',
            [$this->name($name), $enabled ? 'true' : 'false', $this->interval($interval), json_encode($allowed, JSON_THROW_ON_ERROR), json_encode((object) $config, JSON_THROW_ON_ERROR), $aiAllowed ? 'true' : 'false', $providerId, $autoActivate ? 'true' : 'false', $id],
        );
    }

    /**
     * Reads "page_type address" lines.
     *
     * @return array<string, list<string>>
     *
     * @throws InvalidArgumentException with a language key
     */
    public static function pagesFrom(string $text): array
    {
        $pages = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            [$type, $url] = array_pad(preg_split('/\s+/', $line, 2) ?: [], 2, '');

            if (! isset(RuleSchema::PAGE_TYPES[$type]) || $url === '') {
                throw new InvalidArgumentException('Sources.error.pageLine');
            }

            $pages[$type][] = $url;
        }

        return $pages;
    }

    /**
     * @return list<string> the non-empty lines
     */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn (string $l): bool => $l !== ''));
    }

    private function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Sources.error.name');
        }

        return $name;
    }

    private function interval(int $minutes): int
    {
        if ($minutes < self::MIN_INTERVAL || $minutes > self::MAX_INTERVAL) {
            throw new InvalidArgumentException('Sources.error.interval');
        }

        return $minutes;
    }

    /** The host of an http(s) address without credentials. */
    private function host(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || strlen($url) > 500) {
            throw new InvalidArgumentException('Sources.error.address');
        }

        try {
            return SourceRepository::hosts([(string) ($parts['host'] ?? '')])[0];
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Sources.error.address');
        }
    }

    /**
     * @param list<string> $hosts
     *
     * @return list<string>
     */
    private function hostList(array $hosts): array
    {
        try {
            return SourceRepository::hosts($hosts);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Sources.error.hosts');
        }
    }
}
