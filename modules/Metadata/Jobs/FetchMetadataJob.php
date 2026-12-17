<?php

declare(strict_types=1);

namespace Modules\Metadata\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;

/**
 * The "fetch_metadata" job: looks up every waiting title and downloads the
 * waiting pictures. When TMDB cannot be asked, the job is handed back for later
 * and everything keeps waiting (MET-06). Without a token it does nothing.
 */
final class FetchMetadataJob implements JobHandler
{
    public const TYPE = 'fetch_metadata';

    private const MAX_WAIT_SECONDS = 3600;

    private const MIN_WAIT_SECONDS = 30;

    public function handle(array $payload, JobContext $context): void
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->token() === '') {
            return;
        }

        $tick = static function () use ($context): void {
            $context->heartbeat();

            // What is done is off the waiting list, so the next run goes on from here.
            if ($context->isStopRequested()) {
                $context->interrupt();
            }
        };

        try {
            service('metadataSync')->run($tick);
            service('expectedEpisodesSync')->run($tick);
            service('artworkSync')?->download($tick);
        } catch (RateLimitedException $e) {
            $context->postpone(min(self::MAX_WAIT_SECONDS, max(self::MIN_WAIT_SECONDS, $e->retryAfterSeconds ?? 60)));
        } catch (ProviderUnavailableException) {
            $context->postpone($config->outageWaitSeconds);
        } catch (AuthenticationException $e) {
            // The message holds no credential.
            throw new PermanentJobFailure($e->getMessage());
        }
    }
}
