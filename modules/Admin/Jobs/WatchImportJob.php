<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Admin\Services\Import\ImportSourceException;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Throwable;

/**
 * One step of an import of watch history (ADM-10): list the source's users, preview, import, or
 * (scheduled) forget the keys of runs whose time is up. The payload names the run and the step;
 * the key stays sealed in the run. A failure fails the run for good and forgets its key; the
 * error says only an HTTP status, "unreachable" or "invalid answer".
 */
final class WatchImportJob implements JobHandler
{
    public const TYPE = 'watch_import';

    public const USERS   = 'users';
    public const PREVIEW = 'preview';
    public const APPLY   = 'apply';
    public const EXPIRE  = 'expire';

    public function handle(array $payload, JobContext $context): void
    {
        $runs = service('watchImports');
        $runs->expire();

        $step = (string) ($payload['step'] ?? '');
        $id   = (int) ($payload['run'] ?? 0);

        if ($step === self::EXPIRE || $id <= 0) {
            return;
        }

        $source = $runs->source($id, service('importHttp'));

        if ($source === null) {
            // Cancelled, expired or gone: nothing to read with.
            $runs->failed($id, 'no key');

            return;
        }

        $runner = service('watchImportRunner');
        $tick   = static function () use ($context): void {
            $context->heartbeat();
        };
        $note = static function (string $text) use ($context): void {
            $context->note($text);
        };

        try {
            match ($step) {
                self::USERS   => $runner->users($id, $source, $tick),
                self::PREVIEW => $runs->previewed($id, $runner->read($id, $source, true, $tick, $note)),
                self::APPLY   => $runs->finished($id, $runner->read($id, $source, false, $tick, $note), $runs->state($id)['created_by'] ?? null),
                default       => throw new PermanentJobFailure('unknown step'),
            };
        } catch (Throwable $e) {
            $error = $e instanceof ImportSourceException || $e instanceof PermanentJobFailure ? $e->getMessage() : 'error';

            if (! $e instanceof ImportSourceException) {
                log_message('error', 'An import step failed: ' . $e::class);
            }

            $runs->failed($id, $error);

            throw new PermanentJobFailure($error);
        }
    }
}
