<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * A free subtitle service with an official API (docs/ARCHITECTURE.md, ADR-021).
 * Adding one is a new class and a line in `Services::subtitleProviders()`.
 */
interface SubtitleProvider
{
    /** Short stable name, stored with every result. */
    public function name(): string;

    /** Whether the credentials it needs are set. */
    public function isConfigured(): bool;

    /**
     * @return list<SubtitleCandidate> best first
     *
     * @throws SubtitleProviderException
     */
    public function search(SubtitleQuery $query): array;

    /**
     * @throws SubtitleProviderException
     */
    public function download(SubtitleCandidate $candidate): ProviderFile;
}
