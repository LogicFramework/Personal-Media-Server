<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * A validated address: scheme, host, port and the part after the host.
 */
final class Target
{
    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $path,
    ) {
    }

    public function url(): string
    {
        $default = $this->scheme === 'https' ? 443 : 80;

        return $this->scheme . '://' . $this->host . ($this->port === $default ? '' : ':' . $this->port) . $this->path;
    }

    /** The path without its query, as robots.txt rules see it. */
    public function pathOnly(): string
    {
        return explode('?', $this->path, 2)[0];
    }
}
