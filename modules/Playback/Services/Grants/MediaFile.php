<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Grants;

final readonly class MediaFile
{
    private const CONTENT_TYPES = [
        'mp4'  => 'video/mp4',
        'm4v'  => 'video/mp4',
        'webm' => 'video/webm',
        'mkv'  => 'video/x-matroska',
        'ts'   => 'video/mp2t',
    ];

    public function __construct(
        public string $rootKey,
        public string $relativePath,
        public string $absolutePath,
    ) {
    }

    /** Value for X-Accel-Redirect: an internal Nginx location, URL-encoded per segment. */
    public function accelUri(): string
    {
        return '/_media/' . $this->rootKey . '/'
            . implode('/', array_map('rawurlencode', explode('/', $this->relativePath)));
    }

    public function contentType(): string
    {
        $extension = strtolower(pathinfo($this->relativePath, PATHINFO_EXTENSION));

        return self::CONTENT_TYPES[$extension] ?? 'application/octet-stream';
    }
}
