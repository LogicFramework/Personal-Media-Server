<?php

declare(strict_types=1);

namespace Modules\Jobs\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Jobs\Services\JobMonitor;
use Modules\Jobs\Services\JobQueue;

class Services extends BaseService
{
    /**
     * The queue on the shared connection, so that a job pushed inside a
     * transaction appears only if that transaction commits.
     */
    public static function jobQueue(bool $getShared = true): JobQueue
    {
        if ($getShared) {
            return static::getSharedInstance('jobQueue');
        }

        return new JobQueue(Database::connect(), config(Jobs::class));
    }

    public static function jobMonitor(bool $getShared = true): JobMonitor
    {
        if ($getShared) {
            return static::getSharedInstance('jobMonitor');
        }

        return new JobMonitor(Database::connect());
    }
}
