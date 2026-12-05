<?php

declare(strict_types=1);

namespace Modules\Library\Support;

final readonly class ResolvedFolder
{
    /**
     * @param string $relativePath Canonical path below the root, "" for the root itself.
     * @param string $path         Resolved absolute path of the folder.
     * @param string $rootPath     Resolved absolute path of the media root.
     */
    public function __construct(
        public string $rootKey,
        public string $relativePath,
        public string $path,
        public string $rootPath,
    ) {
    }
}
