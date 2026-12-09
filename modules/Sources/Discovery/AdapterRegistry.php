<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

/**
 * The adapters in the order of the discovery chain (EXTERNAL-SOURCES §2): an
 * official API the administrator chose, then WordPress REST, feeds,
 * structured data and the source's stored extraction rules. AI analysis is not an adapter and is never reached from here.
 */
final class AdapterRegistry
{
    /** @var array<string, OfficialApiAdapter> */
    private array $official = [];

    /** @var list<SourceAdapter> */
    private array $generic;

    /**
     * @param list<OfficialApiAdapter> $official
     */
    public function __construct(array $official = [], ?RulesAdapter $rules = null)
    {
        foreach ($official as $adapter) {
            $this->official[$adapter->name()] = $adapter;
        }

        $this->generic = [new WordPressRestAdapter(), new FeedAdapter(), new StructuredDataAdapter(), ...($rules === null ? [] : [$rules])];
    }

    /**
     * @return list<SourceAdapter> in chain order for this source
     */
    public function chainFor(SourceEndpoint $source): array
    {
        $api = $source->apiAdapter !== null && isset($this->official[$source->apiAdapter]) ? [$this->official[$source->apiAdapter]] : [];

        // Pages listed for a show are what the administrator wants read: they come before the
        // site-wide methods, which would bring in every other show too.
        $links = $source->rulePages !== [] ? [new PageLinksAdapter()] : [];

        return [...$api, ...$links, ...$this->generic];
    }
}
