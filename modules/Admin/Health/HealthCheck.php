<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

/**
 * One area of the health check. Implementations only look: they change nothing
 * and write no file.
 */
interface HealthCheck
{
    /** Names the area if the check itself breaks. */
    public function label(): Text|string;

    /**
     * @return list<CheckResult>
     */
    public function run(): array;
}
