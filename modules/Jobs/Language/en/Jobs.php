<?php

return [
    'invalidOptions' => 'Invalid options. See: php spark help jobs:work',
    'workerStarted'  => 'Worker started for queue(s): {0}',
    'workerStopped'  => 'Worker stopped.',
    'stopping'       => 'Stop requested. Finishing the current job.',
    'jobFinished'    => 'Job {0} ({1}): {2}',
    'lost'           => 'taken over after it was considered stale',
    'scheduled'      => 'Enqueued: {0}. Recovered: {1}. Pruned: {2}.',
    'status'         => [
        'queued'    => 'queued again',
        'running'   => 'running',
        'done'      => 'done',
        'failed'    => 'failed',
        'cancelled' => 'cancelled',
    ],
];
