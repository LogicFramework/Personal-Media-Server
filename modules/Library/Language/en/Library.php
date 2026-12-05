<?php

declare(strict_types=1);

return [
    'error' => [
        'id'               => 'Give the numeric id shown by library:list.',
        'name'             => 'The name must have 1 to 100 characters.',
        'nameTaken'        => 'A library with this name exists.',
        'kind'             => 'The kind must be "movies" or "shows".',
        'interval'         => 'The scan interval must be at least 5 minutes.',
        'unknownLibrary'   => 'There is no such library.',
        'unknownFolder'    => 'There is no such library folder.',
        'unknownRoot'      => 'This media root is not configured.',
        'folder'           => 'The folder does not exist, cannot be read, or is not inside the media root.',
        'overlap'          => 'The folder overlaps one that already belongs to a library.',
        'folderHasEntries' => 'There are catalog entries for these files. Delete them explicitly to continue.',
        'disabled'         => 'The library is disabled.',
    ],
    'cli' => [
        'created'       => 'Library {0} created: {1}',
        'folderAdded'   => 'Folder {0} added: {1}',
        'folderRemoved' => 'Folder removed.',
        'deleted'       => 'Library deleted.',
        'none'          => 'There are no libraries.',
        'library'       => '{0}  {1} ({2})',
        'folder'        => 'folder {0}  {1}',
        'queued'        => 'Scan queued as job {0}.',
        'alreadyQueued' => 'Job {0} is already scanning this library or waiting to. Nothing was added.',
        'purged'        => '{0} entries removed.',
    ],
];
