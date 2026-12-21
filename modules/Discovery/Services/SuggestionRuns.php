<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use CodeIgniter\I18n\Time;
use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\TasteMarks;
use Modules\Discovery\Config\Discovery;
use Modules\Discovery\Jobs\BuildSuggestionsJob;
use Modules\Discovery\Repositories\SuggestionRepository;
use Modules\Identity\Models\ProfileModel;
use Modules\Jobs\Services\JobQueue;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryAccess;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\Sync\CandidateLookup;
use Modules\Metadata\Services\Sync\PersonLookup;

/**
 * When a profile's suggestions are built, and the TMDB lookups a build may ask for: at most
 * `dailyRequests` a day for one profile (§9).
 */
class SuggestionRuns
{
    public function __construct(
        private readonly Discovery $config,
        private readonly SuggestionBuilder $builder,
        private readonly SuggestionRepository $store,
        private readonly TasteMarks $marks,
        private readonly StateOverview $states,
        private readonly OnServer $onServer,
        private readonly PersonLookup $people,
        private readonly CandidateLookup $records,
        private readonly JobQueue $queue,
        private readonly LibraryAccess $access,
    ) {
    }

    /**
     * Whether the account has Discover. Suggestions are titles the server does not have, of
     * any age rating, so an account with an age limit (PRO-05) has none; administrators are
     * never limited.
     */
    public function isOpenTo(Actor $actor): bool
    {
        return $this->access->ageLimit($actor) === null;
    }

    /**
     * Queues a build of the profile's suggestions. A build already queued is not queued twice.
     *
     * @param int $delaySeconds so that several changes in a row build once
     */
    public function requestBuild(int $profileId, int $delaySeconds = 0): void
    {
        $this->queue->push(BuildSuggestionsJob::TYPE, ['profile_id' => $profileId], delaySeconds: $delaySeconds, dedupeKey: BuildSuggestionsJob::TYPE . ':' . $profileId);
    }

    /** A change of what the profile marked or watched: built a little later. */
    public function tasteChanged(int $profileId): void
    {
        $this->requestBuild($profileId, $this->config->rebuildDelaySeconds);
    }

    /** The daily build, for every profile that did anything lately. */
    public function scheduleActive(): void
    {
        $since = Time::now('UTC')->subDays($this->config->activeDays);

        foreach (array_unique([...$this->marks->activeProfiles($since), ...$this->states->activeProfiles($since)]) as $profileId) {
            $this->requestBuild($profileId);
        }
    }

    /**
     * Builds the profile's suggestions with what is stored, takes off its wanted list what
     * arrived on the server, and queues the lookups today's allowance still covers. Without a
     * TMDB token it does nothing.
     *
     * @return int|null in how many seconds to build again: soon when the profile changed something
     *                  while this build ran, later when lookups were queued; null for not at all
     */
    public function run(int $profileId): ?int
    {
        if (config(Metadata::class)->token() === '') {
            return null;
        }

        $actor = $this->actorOf($profileId);

        if ($actor === null || ! $this->isOpenTo($actor)) {
            return null;
        }

        $start  = Time::now('UTC');
        $result = $this->builder->build($actor, $profileId);
        $wanted = array_map(static fn (array $w): string => $w['kind'] . ':' . $w['tmdbId'], $this->marks->wanted($profileId));

        foreach (array_keys($this->onServer->titles($actor, $wanted)) as $key) {
            [$kind, $id] = SuggestionBuilder::split($key);
            $this->marks->unwant($profileId, $kind, $id);
        }

        $day    = Time::now('UTC')->format('Y-m-d');
        $left   = max(0, $this->config->dailyRequests - $this->store->used($profileId, $day));
        $queued = 0;

        foreach ($result->lookups as [$type, $kind, $id, $name]) {
            if ($queued >= $left) {
                break;
            }

            // A title the build names was marked, wanted or is a part of a collection: it may get a row again.
            if ($type === 'person' ? $this->people->requestInBackground($id) : $this->records->request($kind, $id, $name, create: true)) {
                $queued++;
            }
        }

        if ($queued > 0) {
            $this->store->addUsed($profileId, $day, $queued);
        }

        // A mark made while this build ran found its job running and queued none of its own.
        if ($this->marks->changedSince($profileId, $start) || $this->states->playedSince($profileId, $start)) {
            return $this->config->rebuildDelaySeconds;
        }

        return $queued > 0 ? $this->config->continueDelaySeconds : null;
    }

    private function actorOf(int $profileId): ?Actor
    {
        $profile = model(ProfileModel::class)->find($profileId);
        $account = $profile === null ? null : auth()->getProvider()->findById((int) $profile['user_id']);

        return $account === null ? null : Actor::of($account);
    }
}
