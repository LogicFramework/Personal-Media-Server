<?php

declare(strict_types=1);

namespace Modules\Subtitles\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Subtitles\Config\Services;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Providers\SubtitleQuery;

/**
 * The "search_subtitles" job: asks the provider and keeps the results. Payload: search_id.
 * A provider failure is recorded on the search, where the page shows it, and ends the
 * job without a retry: a person asks again.
 */
final class SearchSubtitlesJob implements JobHandler
{
    public const TYPE = 'search_subtitles';

    public function handle(array $payload, JobContext $context): void
    {
        $id = $payload['search_id'] ?? null;

        if (! is_int($id)) {
            throw new PermanentJobFailure('Invalid subtitle search payload.');
        }

        $repository = Services::subtitleSearchRepository();
        $search     = $repository->searchById($id);

        // The file was removed while the job waited, or the search was started again.
        if ($search === null || $search['status'] !== 'pending') {
            return;
        }

        $provider = Services::subtitleProviders()->named((string) $search['provider']);

        try {
            $query   = SubtitleQuery::fromArray(json_decode((string) $search['query'], true) ?: []);
            $results = ($provider ?? throw new SubtitleProviderException(SubtitleProviderException::NOT_CONFIGURED))->search($query);
        } catch (SubtitleProviderException $e) {
            $repository->failSearch($id, $e->errorCode);
            log_message('warning', 'Subtitle search {id} failed: {code}.', ['id' => $id, 'code' => $e->errorCode]);

            return;
        }

        $repository->completeSearch($id, array_map(static fn ($c): array => $c->toArray(), $results));
    }
}
