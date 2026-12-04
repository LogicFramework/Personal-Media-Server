<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Modules\Playback\Config\Services;
use Throwable;

class Supervise extends BaseCommand
{
    private const POLL_MICROSECONDS = 500_000;

    protected $group       = 'Streaming';
    protected $name        = 'stream:supervise';
    protected $description = 'Runs the FFmpeg stream supervisor until stopped.';

    private bool $stopping = false;

    public function run(array $params): int
    {
        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }

        $supervisor = Services::supervisor();
        $booted     = false;
        CLI::write('Stream supervisor started.');

        while (! $this->stopping) {
            try {
                // Retried until it works: the database or its migrations may not be ready yet.
                if (! $booted) {
                    $supervisor->boot();
                    $booted = true;
                }

                $supervisor->tick();
            } catch (Throwable $e) {
                log_message('error', 'Stream supervisor: ' . $e::class . ': ' . $e->getMessage());
                CLI::error('Tick failed: ' . $e::class);
                sleep(2);
                Database::connect()->reconnect();
            }

            usleep(self::POLL_MICROSECONDS);
        }

        $supervisor->shutdown();
        CLI::write('Stream supervisor stopped.');

        return EXIT_SUCCESS;
    }
}
