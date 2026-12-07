<?php

declare(strict_types=1);

namespace Modules\Subtitles\Http;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers lower-case names
     */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
    ) {
    }
}
