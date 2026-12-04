<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests\Support;

use Closure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Does whatever the test says.
 */
final class ScriptedHandler implements JobHandler
{
    /**
     * @var (Closure(array<array-key, mixed>, JobContext): void)|null
     */
    public static ?Closure $script = null;

    /**
     * @var list<array<array-key, mixed>>
     */
    public static array $payloads = [];

    public static function reset(): void
    {
        self::$script   = null;
        self::$payloads = [];
    }

    public function handle(array $payload, JobContext $context): void
    {
        self::$payloads[] = $payload;

        if (self::$script !== null) {
            (self::$script)($payload, $context);
        }
    }
}
