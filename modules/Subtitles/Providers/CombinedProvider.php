<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * Asks every configured provider and merges the answers, best first. A search
 * fails only when every provider that was asked failed; results keep the name of
 * the provider they came from, which is the one a download is sent to.
 */
final class CombinedProvider implements SubtitleProvider
{
    public const NAME = 'all';

    /** @var list<SubtitleProvider> */
    private readonly array $providers;

    public function __construct(private readonly int $maxResults, SubtitleProvider ...$providers)
    {
        $this->providers = array_values($providers);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function isConfigured(): bool
    {
        return $this->asked() !== [];
    }

    public function search(SubtitleQuery $query): array
    {
        $asked = $this->asked();

        if ($asked === []) {
            throw new SubtitleProviderException(SubtitleProviderException::NOT_CONFIGURED, 'No subtitle provider is configured.');
        }

        $found = [];
        $failure = null;
        $worked = false;

        foreach ($asked as $provider) {
            try {
                array_push($found, ...$provider->search($query));
                $worked = true;
            } catch (SubtitleProviderException $e) {
                // The first failure is the one reported, if none of the others answers.
                $failure ??= $e;
                log_message('warning', 'Subtitle provider {name} failed: {code}.', ['name' => $provider->name(), 'code' => $e->errorCode]);
            }
        }

        if (! $worked) {
            throw $failure;
        }

        usort($found, static fn (SubtitleCandidate $a, SubtitleCandidate $b): int => $b->score <=> $a->score);

        return array_slice($found, 0, $this->maxResults);
    }

    public function download(SubtitleCandidate $candidate): ProviderFile
    {
        foreach ($this->providers as $provider) {
            if ($provider->name() === $candidate->provider) {
                return $provider->download($candidate);
            }
        }

        throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'Unknown subtitle provider.');
    }

    /**
     * @return list<SubtitleProvider>
     */
    private function asked(): array
    {
        return array_values(array_filter($this->providers, static fn (SubtitleProvider $p): bool => $p->isConfigured()));
    }
}
