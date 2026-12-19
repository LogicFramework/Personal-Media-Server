<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests\Support;

use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProvider;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Providers\SubtitleQuery;
use Throwable;

final class FakeProvider implements SubtitleProvider
{
    /** @var list<SubtitleQuery> */
    public array $searches = [];

    public int $downloads = 0;

    /** Thrown by download() in place of an answer. */
    public ?Throwable $crash = null;

    /**
     * @param list<SubtitleCandidate> $results
     */
    public function __construct(
        public array $results = [],
        public ?ProviderFile $file = null,
        public ?string $failWith = null,
        public bool $configured = true,
        public string $name = 'subdl',
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function search(SubtitleQuery $query): array
    {
        $this->searches[] = $query;

        if ($this->failWith !== null) {
            throw new SubtitleProviderException($this->failWith);
        }

        return $this->results;
    }

    public function download(SubtitleCandidate $candidate): ProviderFile
    {
        $this->downloads++;

        if ($this->crash !== null) {
            throw $this->crash;
        }

        if ($this->failWith !== null) {
            throw new SubtitleProviderException($this->failWith);
        }

        return $this->file ?? throw new SubtitleProviderException(SubtitleProviderException::NO_FILE);
    }
}
