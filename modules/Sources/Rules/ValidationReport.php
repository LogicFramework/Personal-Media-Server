<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

final class ValidationReport
{
    /**
     * @param list<array{check: string, passed: bool, detail: string}> $checks
     * @param list<array<string, mixed>>                              $preview a few extracted items, for the administrator's approval
     */
    public function __construct(
        public readonly array $checks,
        public readonly int $items,
        public readonly array $preview,
    ) {
    }

    public function passed(): bool
    {
        foreach ($this->checks as $check) {
            if (! $check['passed']) {
                return false;
            }
        }

        return $this->checks !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['passed' => $this->passed(), 'items' => $this->items, 'checks' => $this->checks, 'preview' => $this->preview];
    }
}
