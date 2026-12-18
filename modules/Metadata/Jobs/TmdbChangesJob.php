<?php

declare(strict_types=1);

namespace Modules\Metadata\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;

/**
 * The "tmdb_changes" job, once a day: reads which records changed at TMDB and has the titles
 * here that are among them looked up again. Without a token it does nothing.
 */
final class TmdbChangesJob implements JobHandler
{
    public const TYPE = 'tmdb_changes';

    public function handle(array $payload, JobContext $context): void
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->token() === '') {
            return;
        }

        try {
            if (service('changeWatch')->run() > 0) {
                FetchRequest::push();
            }
        } catch (RateLimitedException $e) {
            $context->postpone(min(3600, max(30, $e->retryAfterSeconds ?? 60)));
        } catch (ProviderUnavailableException) {
            $context->postpone($config->outageWaitSeconds);
        } catch (AuthenticationException $e) {
            // The message holds no credential.
            throw new PermanentJobFailure($e->getMessage());
        }
    }
}
