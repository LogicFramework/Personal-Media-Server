<?php

declare(strict_types=1);

namespace Modules\Library\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Library\Scan\ScanKind;

/**
 * The "scan_library" job. Payload: library_id, kind, accept_empty (folder ids).
 */
final class ScanLibraryJob implements JobHandler
{
    public const TYPE = 'scan_library';

    public function handle(array $payload, JobContext $context): void
    {
        $libraryId = $payload['library_id'] ?? null;
        $kind      = ScanKind::tryFrom((string) ($payload['kind'] ?? ScanKind::Incremental->value));

        if (! is_int($libraryId) || $kind === null) {
            throw new PermanentJobFailure('Invalid scan job payload.');
        }

        // Anything but a list of folder ids confirms nothing.
        $empty = $payload['accept_empty'] ?? [];
        $empty = is_array($empty) ? array_values(array_filter($empty, is_int(...))) : [];

        $reached = 0;

        service('libraryScanner')->scan(
            $libraryId,
            $kind,
            $empty,
            static function (int $percent, string $note = '') use ($context, &$reached): void {
                $reached = max($reached, $percent);

                if ($note !== '') {
                    $context->note($note);
                }

                $context->progress($reached);

                // A scan resumes cheaply: finished files are not read again.
                if ($context->isStopRequested()) {
                    $context->interrupt();
                }
            },
        );
    }
}
