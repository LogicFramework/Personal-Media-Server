<?php

declare(strict_types=1);

/*
 * A second PHP process for the concurrency and signal tests. It boots the
 * application against the test database.
 *
 *   php process.php reserve <barrier>       takes and completes jobs, printing their ids
 *   php process.php work [spark options]    runs jobs:work with SlowHandler as type "slow"
 */

use Config\Database;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Tests\Support\SlowHandler;

chdir(dirname(__DIR__, 4));

define('HOMEPATH', getcwd() . DIRECTORY_SEPARATOR);
define('CONFIGPATH', HOMEPATH . 'app/Config/');
define('PUBLICPATH', HOMEPATH . 'public/');

require HOMEPATH . 'vendor/codeigniter4/framework/system/Test/bootstrap.php';

$mode = $argv[1] ?? '';

if ($mode === 'reserve') {
    $db    = Database::connect();
    $queue = service('jobQueue');

    echo "ready\n";
    // Waits until the test releases the barrier, so that all processes start together.
    // PostgreSQL: an advisory lock key; SQLite: the path of a file that appears.
    if (str_contains($db->DBDriver, 'Sqlite')) {
        while (! is_file($argv[2])) {
            usleep(5000);
        }
    } else {
        $db->query('SELECT pg_advisory_lock_shared(?)', [(int) $argv[2]]);
    }

    while (($job = $queue->reserve(['default'])) !== null) {
        echo $job->id, "\n";
        usleep(2000);
        $queue->heartbeat($job, 50);
        $queue->complete($job);
    }

    exit(0);
}

if ($mode === 'work') {
    $config                    = config(Jobs::class);
    $config->handlers          = ['slow' => SlowHandler::class];
    $config->heartbeatInterval = 0;

    command('jobs:work ' . implode(' ', array_slice($argv, 2)));

    exit(0);
}

exit(2);
