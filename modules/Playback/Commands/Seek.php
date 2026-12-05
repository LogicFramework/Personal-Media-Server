<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Playback\Config\Services;

/**
 * Proof of concept only: stands in for POST /api/v1/playback/{id}/seek.
 */
class Seek extends BaseCommand
{
    protected $group       = 'PoC';
    protected $name        = 'poc:seek';
    protected $description = 'Restarts an HLS session at another position, or shows its state.';
    protected $usage       = 'poc:seek <id> [seconds]';
    protected $arguments   = ['id' => 'Grant id printed by poc:grant', 'seconds' => 'New position in the file'];

    public function run(array $params): int
    {
        $id      = $params[0] ?? '';
        $seconds = $params[1] ?? null;

        if ($seconds !== null && (! is_numeric($seconds) || ! Services::grants()->seek($id, (int) round((float) $seconds * 1000)))) {
            CLI::error('No active HLS session with that id, or invalid position.');

            return EXIT_ERROR;
        }

        $state = Services::grants()->state($id);

        if ($state === null) {
            CLI::error('No session with that id.');

            return EXIT_ERROR;
        }

        foreach ($state as $name => $value) {
            CLI::write($name . ': ' . ($value ?? '-'));
        }

        return EXIT_SUCCESS;
    }
}
