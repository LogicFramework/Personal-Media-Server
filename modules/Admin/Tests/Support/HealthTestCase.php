<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Status;

abstract class HealthTestCase extends CIUnitTestCase
{
    /**
     * @param list<CheckResult> $results
     *
     * @return array<string, Status> status by name
     */
    protected function statuses(array $results): array
    {
        return array_column(
            array_map(static fn (CheckResult $result): array => [$result->name, $result->status], $results),
            1,
            0,
        );
    }

    /**
     * @param list<CheckResult> $results
     */
    protected function text(array $results): string
    {
        return implode("\n", array_map(
            static fn (CheckResult $result): string => $result->name . ': ' . $result->detail,
            $results,
        ));
    }
}
