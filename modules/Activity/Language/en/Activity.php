<?php

declare(strict_types=1);

return [
    'error' => [
        'notFound'    => 'Title not found.',
        'notListable' => 'Only movies and shows can be kept in a list.',
        'validation'  => 'The request is not valid.',
        'mediaFile'   => 'The media file must be a positive number.',
        'listNotFound' => 'List not found.',
        'listName' => 'A list needs a name of at most 100 characters.',
        'tooMany' => 'There is no room for more: at most 100 lists of 1000 titles each.',
        'notificationIds' => 'Name the notifications as a list of up to 500 ids, or send "all": true.',
        'shareWith' => 'A list can be shared only with other accounts of this server.',
    ],
];
