<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

/**
 * A downloaded subtitle file, before anything has checked it.
 */
final readonly class ProviderFile
{
    public function __construct(
        public string $name,
        public string $content,
    ) {
    }
}
