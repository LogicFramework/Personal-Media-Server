<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\UrlPolicy;

/**
 * What a source said is untrusted data (EXTERNAL-SOURCES §4, §6): names are
 * cleaned and bounded, numbers must be plausible, the canonical address must be
 * on the source's hosts, and an enclosure address on a foreign host is dropped.
 */
final class ItemValidator
{
    public function __construct(private readonly UrlPolicy $policy = new UrlPolicy())
    {
    }

    /**
     * @param list<ExternalItem> $items
     *
     * @return list<ExternalItem> valid items, once each
     */
    public function valid(array $items, FetchRules $rules): array
    {
        $valid = [];

        foreach ($items as $item) {
            $clean = $this->clean($item, $rules);

            if ($clean !== null) {
                $valid[$clean->key()] ??= $clean;
            }
        }

        return array_values($valid);
    }

    private function clean(ExternalItem $item, FetchRules $rules): ?ExternalItem
    {
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $item->name));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > 300 || ! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        $season  = $item->seasonNumber;
        $episode = $item->episodeNumber;

        if (($season !== null && $season > 200) || ($episode !== null && $episode > 9999)) {
            return null;
        }

        if ($item->kind === ExternalItem::EPISODE && ($season === null || $episode === null)) {
            return null;
        }

        if ($item->kind === ExternalItem::SEASON && $season === null) {
            return null;
        }

        if (! $this->onSource($item->canonicalUrl, $rules)) {
            return null;
        }

        $enclosure = $item->enclosureUrl !== null && $this->onSource($item->enclosureUrl, $rules) ? $item->enclosureUrl : null;
        $future    = new \DateTimeImmutable('+2 days');
        $published = $item->publishedAt !== null && $item->publishedAt <= $future && (int) $item->publishedAt->format('Y') >= 1900 ? $item->publishedAt : null;

        return new ExternalItem($item->kind, $name, $item->canonicalUrl, $season, $episode, $published, $enclosure, $item->guid);
    }

    private function onSource(string $url, FetchRules $rules): bool
    {
        try {
            $this->policy->check($url, $rules->allowedHosts, $rules->extraPorts);

            return true;
        } catch (FetchException) {
            return false;
        }
    }
}
