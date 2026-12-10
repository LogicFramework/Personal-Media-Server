<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\WorkerPresence;

/**
 * Two workers run side by side: only the one of the `default` queue says that jobs are being run.
 *
 * @internal
 */
final class WorkerPresenceTest extends CIUnitTestCase
{
    public function testOnlyAWorkerOfTheDefaultQueueLeavesTheMark(): void
    {
        $config = new Jobs();

        $this->assertNotNull(WorkerPresence::forQueues(['default'], $config));
        $this->assertNotNull(WorkerPresence::forQueues(['default', 'interactive'], $config));
        $this->assertNull(WorkerPresence::forQueues(['interactive'], $config));
    }
}
