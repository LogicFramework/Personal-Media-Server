<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Throwable;

final class FakeCheck implements HealthCheck
{
    /**
     * @param list<CheckResult> $results
     */
    public function __construct(
        private readonly array $results = [],
        private readonly ?Throwable $failure = null,
    ) {
    }

    public function label(): string
    {
        return 'Fake area';
    }

    public function run(): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->results;
    }
}
