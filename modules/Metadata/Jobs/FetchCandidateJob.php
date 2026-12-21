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
 * The "fetch_candidate" job: the own record of one movie or show the server does not have.
 * Without a token it does nothing.
 */
final class FetchCandidateJob implements JobHandler
{
    public const TYPE = 'fetch_candidate';

    public function handle(array $payload, JobContext $context): void
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);
        $kind   = $payload['kind'] ?? null;
        $id     = $payload['tmdb_id'] ?? null;

        if ($config->token() === '' || ! is_string($kind) || ! is_int($id)) {
            return;
        }

        try {
            service('candidateLookup')->fetch($kind, $id);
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
