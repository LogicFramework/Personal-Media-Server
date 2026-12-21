<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

final readonly class WalkResult
{
    /**
     * @param array<string, FoundFile> $files   Video files by relative path.
     * @param list<string>             $unknown Relative paths that could not be examined. Nothing
     *                                          at or below them may be declared missing.
     * @param list<string>             $errors
     * @param array<string, FoundFile> $nfos    NFO files by relative path (REC-08).
     */
    public function __construct(
        public array $files,
        public array $unknown = [],
        public array $errors = [],
        public array $nfos = [],
    ) {
    }

    public function isUnknown(string $relativePath): bool
    {
        foreach ($this->unknown as $unknown) {
            if ($relativePath === $unknown || str_starts_with($relativePath, $unknown . '/')) {
                return true;
            }
        }

        return false;
    }
}
