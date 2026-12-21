<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Config\Pms;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Sessions\PlaybackLimits;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Throwable;

class Supervise extends BaseCommand
{
    private const POLL_MICROSECONDS = 500_000;

    /** How often limits saved on the Settings page are looked for. */
    private const LIMITS_SECONDS = 10;

    protected $group       = 'Streaming';
    protected $name        = 'stream:supervise';
    protected $description = 'Runs the FFmpeg stream supervisor until stopped.';

    private bool $stopping = false;

    public function run(array $params): int
    {
        // Held until this process ends: booting kills streams another one owns.
        $lock = Services::supervisorLock();

        if (! $lock->acquire()) {
            CLI::error('Another stream supervisor is already running.');

            return EXIT_ERROR;
        }

        $supervisor = Services::supervisor();

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT, SIGQUIT, SIGHUP] as $signal) {
            pcntl_signal($signal, function () use ($supervisor): void {
                $this->stopping = true;
                $supervisor->requestStop();
            });
        }

        $booted       = false;
        $failingSince = null;
        $limitsAt     = 0;
        $idleSeconds  = config(Pms::class)->streamIdleSeconds;
        CLI::write('Stream supervisor started.');

        try {
            while (! $this->stopping) {
                try {
                    // Retried until it works: the database or its migrations may not be ready yet.
                    if (! $booted) {
                        $supervisor->boot();
                        $booted = true;
                    }

                    if (time() - $limitsAt >= self::LIMITS_SECONDS) {
                        // The settings are cached for the life of the process.
                        Services::resetSingle('settings');
                        $limits      = PlaybackLimits::current();
                        $idleSeconds = $limits->streamIdleSeconds;
                        $limitsAt    = time();
                        $supervisor->applyLimits($limits);
                        $supervisor->applyTranscoding(TranscodeSettings::current());
                    }

                    $supervisor->tick();
                    $failingSince = null;
                } catch (Throwable $e) {
                    log_message('error', 'Stream supervisor: ' . $e::class . ': ' . $e->getMessage());
                    CLI::error('Tick failed: ' . $e::class);
                    $failingSince ??= time();

                    // Without the database no request is authorized and no
                    // revocation is seen, so streams must not simply carry on.
                    if (time() - $failingSince >= $idleSeconds) {
                        $supervisor->shutdown();
                    }

                    sleep(2);
                    $this->reconnect();
                }

                usleep(self::POLL_MICROSECONDS);
            }
        } finally {
            $supervisor->shutdown();
            $lock->release();
        }

        CLI::write('Stream supervisor stopped.');

        return EXIT_SUCCESS;
    }

    private function reconnect(): void
    {
        try {
            Database::connect()->reconnect();
        } catch (Throwable $e) {
            log_message('error', 'Stream supervisor could not reconnect: ' . $e::class);
        }
    }
}
