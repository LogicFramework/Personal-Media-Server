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
    /** Minutes between scans of a source that has a followed show. */
    public const DEFAULT_INTERVAL = 360;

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
            'INSERT INTO ' . $this->table('external_sources') . ' (name, base_url, allowed_hosts, scan_interval_minutes, terms_confirmed_by, terms_confirmed_at) VALUES (?, ?, ?, ?, ?, now()) RETURNING id',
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
    /**
     * A source from nothing but its address: the name is the host's, the host is the only one
     * allowed, it is switched on, it is scanned every six hours (while a show of it is followed), and the one AI
     * provider there is, if there is exactly one, may analyse it.
     *
     * @param list<array{id: mixed}> $providers the AI providers that exist
     */
    public function createFromAddress(string $baseUrl, array $providers, int $adminId): int
    {
        $baseUrl = trim($baseUrl);
        $host    = $this->host($baseUrl);
        $id      = $this->create(mb_substr((string) preg_replace('/^www\d*\./', '', $host), 0, 80), $baseUrl, [], self::DEFAULT_INTERVAL, $adminId);

        // Adding it switches it on: nothing else is asked. Who added it and when is recorded.
        $this->execute('UPDATE ' . $this->table('external_sources') . ' SET enabled = ? WHERE id = ?', [true, $id]);

        // An address with a path is the page of a show: that page is read, not the whole site.
        if (trim((string) parse_url($baseUrl, PHP_URL_PATH), '/') !== '') {
            $this->addShowPage($id, $baseUrl);
        }

        if (count($providers) === 1) {
            $this->execute(
                'UPDATE ' . $this->table('external_sources') . ' SET ai_allowed = ?, ai_provider_id = ? WHERE id = ?',
                [true, (int) $providers[0]['id'], $id],
            );
        }

        return $id;
    }

    /**
     * The shows a source has episodes of, found by its scans.
     *
     * @return list<array{name: string, episodes: int, latest: ?string}> by name
     */
    public function shows(int $sourceId): array
    {
        return array_map(
            static fn (array $r): array => ['name' => (string) $r['name'], 'episodes' => (int) $r['episodes'], 'latest' => $r['latest'] === null ? null : (string) $r['latest']],
            $this->rows(
                'SELECT name, count(*) AS episodes, max(published_at) AS latest FROM ' . $this->table('external_items') . "
                 WHERE source_id = ? AND kind = 'episode' GROUP BY pms_fold(name), name ORDER BY pms_fold(name) LIMIT 2000",
                [$sourceId],
            ),
        );
    }

    /**
     * Deletes a source; its items, rule sets, samples, scan runs and download tasks go with it.
     * Files already imported stay where they are: nothing here touches a media folder.
     */
    public function delete(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$id]);
    }

    /**
     * Adds the page of a show (with a link to each of its episodes) to what the source reads.
     *
     * @throws InvalidArgumentException when the address is not on a host the source may use
     */
    public function addShowPage(int $id, string $url): void
    {
        $this->changePages($id, $url, true);
    }

    /** Corrects the address of a show page. */
    public function replaceShowPage(int $id, string $old, string $new): void
    {
        $this->changePages($id, $new, true);

        if (trim($old) !== trim($new)) {
            $this->changePages($id, $old, false);
        }
    }

    public function setAi(int $id, ?int $providerId): void
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . ' SET ai_allowed = ?, ai_provider_id = ? WHERE id = ?',
            [$providerId !== null, $providerId, $id],
        );
    }

    public function removeShowPage(int $id, string $url): void
    {
        $this->changePages($id, $url, false);
    }

    private function changePages(int $id, string $url, bool $add): void
    {
        $source = $this->row('SELECT allowed_hosts, method_config FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$id]);

        if ($source === null) {
            throw new InvalidArgumentException('Sources.error.unknown');
        }

        $url = trim($url);

        if ($add && ! in_array($this->host($url), array_map('strval', (array) json_decode((string) $source['allowed_hosts'], true)), true)) {
            throw new InvalidArgumentException('Sources.error.addressHost');
        }

        $config = is_array($decoded = json_decode((string) $source['method_config'], true)) ? $decoded : [];
        $pages  = array_values(array_map('strval', (array) ($config['rule_pages']['episode_list'] ?? [])));
        $pages  = $add ? array_values(array_unique([...$pages, $url])) : array_values(array_diff($pages, [$url]));

        if ($pages === []) {
            unset($config['rule_pages']['episode_list']);
        } else {
            $config['rule_pages']['episode_list'] = $pages;
        }

        $this->execute('UPDATE ' . $this->table('external_sources') . ' SET method_config = ? WHERE id = ?', [json_encode((object) $config, JSON_THROW_ON_ERROR), $id]);
    }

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
            'UPDATE ' . $this->table('external_sources') . ' SET name = ?, enabled = ?, scan_interval_minutes = ?, allowed_hosts = ?, method_config = ?, ai_allowed = ?, ai_provider_id = ?, auto_activate = ? WHERE id = ?',
            [$this->name($name), $enabled, $this->interval($interval), json_encode($allowed, JSON_THROW_ON_ERROR), json_encode((object) $config, JSON_THROW_ON_ERROR), $aiAllowed, $providerId, $autoActivate, $id],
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
