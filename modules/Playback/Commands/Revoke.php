<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Playback\Config\Services;

class Revoke extends BaseCommand
{
    protected $group       = 'PoC';
    protected $name        = 'poc:revoke';
    protected $description = 'Revokes a playback grant.';
    protected $usage       = 'poc:revoke <id>';
    protected $arguments   = ['id' => 'Grant id printed by poc:grant'];

    public function run(array $params): int
    {
        if (! Services::grants()->revoke($params[0] ?? '')) {
            CLI::error('No active grant with that id.');

            return EXIT_ERROR;
        }

        CLI::write('Revoked.');

        return EXIT_SUCCESS;
    }
}
