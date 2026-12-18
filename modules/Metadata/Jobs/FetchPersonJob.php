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
 * The "fetch_person" job: the record and photograph of one person, asked for when their page
 * was opened. Without a token it does nothing.
 */
final class FetchPersonJob implements JobHandler
{
    public const TYPE = 'fetch_person';

    public function handle(array $payload, JobContext $context): void
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);
        $id     = $payload['person_id'] ?? null;

        if ($config->token() === '' || ! is_int($id)) {
            return;
        }

        try {
            service('personLookup')->fetch($id);
            service('artworkSync')?->download(static fn () => $context->heartbeat());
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
