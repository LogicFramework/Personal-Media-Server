<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;

class AuthGroups extends ShieldAuthGroups
{
    public string $defaultGroup = 'member';

    public array $groups = [
        'admin' => [
            'title'       => 'Administrator',
            'description' => 'Manages libraries, accounts, jobs and settings.',
        ],
        'member' => [
            'title'       => 'Member',
            'description' => 'Signs in and uses profiles.',
        ],
    ];

    public array $permissions = [
        'admin.access' => 'Can use the administration area',
    ];

    public array $matrix = [
        'admin'  => ['admin.access'],
        'member' => [],
    ];
}
