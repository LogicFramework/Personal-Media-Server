<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * The providers this server knows, in order of preference.
 */
final class ProviderRegistry
{
    /** @var list<SubtitleProvider> */
    private readonly array $providers;

    public function __construct(SubtitleProvider ...$providers)
    {
        $this->providers = array_values($providers);
    }

    /** The first that has its credentials. */
    public function configured(): ?SubtitleProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->isConfigured()) {
                return $provider;
            }
        }

        return null;
    }

    public function named(string $name): ?SubtitleProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }

        return null;
    }
}
