<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use Closure;

/**
 * Work that must not add to the time a request takes to answer. Under PHP-FPM it runs once the
 * response has left; where that is impossible (the command line, tests) it runs at once.
 */
final class AfterResponse
{
    /** @param (Closure(Closure(): void): void)|null $later takes the work to run later; null runs it now */
    public function __construct(private readonly ?Closure $later = null)
    {
    }

    public static function forThisProcess(): self
    {
        if (! function_exists('fastcgi_finish_request')) {
            return new self();
        }

        return new self(static function (Closure $task): void {
            register_shutdown_function(static function () use ($task): void {
                // The next request of this browser must not wait for the session either.
                session_write_close();
                fastcgi_finish_request();
                $task();
            });
        });
    }

    /** @param Closure(): void $task */
    public function run(Closure $task): void
    {
        $this->later === null ? $task() : ($this->later)($task);
    }
}
