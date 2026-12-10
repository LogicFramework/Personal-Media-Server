<?php

declare(strict_types=1);

namespace Modules\Subtitles\Services;

use Modules\Catalog\Services\Catalog;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\Profile;
use Modules\Jobs\Services\JobQueue;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\PlayableFile;
use Modules\Library\Services\PlayableFiles;
use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Jobs\DownloadSubtitleJob;
use Modules\Subtitles\Jobs\SearchSubtitlesJob;
use Modules\Subtitles\Providers\ProviderRegistry;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProvider;
use Modules\Subtitles\Providers\SubtitleQuery;
use Modules\Subtitles\Repositories\SubtitleSearchRepository;

/**
 * The web side of subtitle search (docs/STREAMING.md, Subtitles from the
 * internet). It decides, caches and queues, and never touches the network: a
 * worker runs the jobs.
 */
class SubtitleSearchService
{
    /**
     * The first provider that is configured is used.
     */
    public function __construct(
        private readonly SubtitleSearchRepository $repository,
        private readonly PlayableFiles $files,
        private readonly Catalog $catalog,
        private readonly JobQueue $queue,
        private readonly ProviderRegistry $providers,
        private readonly Subtitles $config,
        private readonly Identity $identity,
    ) {
    }

    /**
     * What is known about subtitles for a file in a language. No request leaves the server.
     *
     * @return array<string, mixed>
     *
     * @throws SubtitleSearchException
     */
    public function state(Actor $actor, Profile $profile, int $fileId, ?string $language): array
    {
        $file     = $this->playable($actor, $fileId);
        $language = $this->language($profile, $language);
        $provider = $this->provider();

        return $this->describe($file, $language, $provider, $provider === null ? null : $this->repository->search($file->id, $provider->name(), $language));
    }

    /**
     * Starts a search unless a recent one can be used. A failed search is only repeated
     * at once when $retry says a person asked again.
     *
     * @return array<string, mixed> as state()
     *
     * @throws SubtitleSearchException
     */
    public function search(Actor $actor, Profile $profile, int $fileId, ?string $language, bool $retry = false): array
    {
        $file     = $this->playable($actor, $fileId);
        $language = $this->language($profile, $language);
        $provider = $this->provider() ?? throw new SubtitleSearchException('not_configured');
        $row      = $this->repository->search($file->id, $provider->name(), $language);

        if ($row !== null && $this->isUsable($row, $retry)) {
            return $this->describe($file, $language, $provider, $row);
        }

        if ($this->repository->searchesSince(3600) >= $this->config->searchesPerHour) {
            throw new SubtitleSearchException('rate_limited', 429);
        }

        $id = $this->repository->markPending($file->id, $provider->name(), $language, $this->query($actor, $file, $language)->toArray());
        $this->queue->push(SearchSubtitlesJob::TYPE, ['search_id' => $id], queue: 'interactive', dedupeKey: SearchSubtitlesJob::TYPE . ':' . $id, maxAttempts: 1);

        return $this->describe($file, $language, $provider, $this->repository->search($file->id, $provider->name(), $language));
    }

    /**
     * Asks for one of the results of an earlier search to be downloaded.
     *
     * @return array<string, mixed> as download()
     *
     * @throws SubtitleSearchException
     */
    public function requestDownload(Actor $actor, Profile $profile, int $fileId, string $candidateId): array
    {
        $file      = $this->playable($actor, $fileId);
        $candidate = $this->candidate($file->id, $candidateId) ?? throw new SubtitleSearchException('unknown_result', 404);
        $latest    = $this->repository->latestDownload($file->id, $candidate->provider, $candidateId);

        if ($latest !== null) {
            $done   = $latest['status'] === 'ready' && $latest['present'] !== null;
            $active = $latest['status'] === 'queued' && $this->queue->isActive(DownloadSubtitleJob::TYPE . ':' . $latest['id']);

            if ($done || $active) {
                return $this->downloadState($latest);
            }
        }

        if ($this->repository->downloadsSince(3600) >= $this->config->downloadsPerHour) {
            throw new SubtitleSearchException('rate_limited', 429);
        }

        $id = $this->repository->createDownload($file->id, $profile->id, $candidate->provider, $candidateId, $candidate->language, $candidate->toArray());
        $this->queue->push(DownloadSubtitleJob::TYPE, ['download_id' => $id], queue: 'interactive', dedupeKey: DownloadSubtitleJob::TYPE . ':' . $id, maxAttempts: 1);

        return $this->downloadState($this->repository->download($id) ?? throw new SubtitleSearchException('unknown_result', 404));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SubtitleSearchException
     */
    public function download(Actor $actor, int $downloadId): array
    {
        $row = $this->repository->download($downloadId) ?? throw new SubtitleSearchException('not_found', 404);

        // Whoever may play the file may see how its subtitle is coming along.
        $this->playable($actor, (int) $row['media_file_id']);

        return $this->downloadState($row);
    }

    /**
     * @param array<string, mixed> $row a subtitle_downloads row
     *
     * @return array<string, mixed>
     */
    private function downloadState(array $row): array
    {
        // A job that was lost or died without a word must not leave a download queued for ever.
        if ($row['status'] === 'queued' && ! $this->queue->isActive(DownloadSubtitleJob::TYPE . ':' . $row['id'])) {
            // Read again: the job may have finished between the two questions.
            $row = $this->repository->download((int) $row['id']) ?? $row;

            if ($row['status'] === 'queued') {
                $row = ['status' => 'failed', 'error_code' => 'interrupted'] + $row;
            }
        }

        $subtitle = $row['subtitle_id'] === null ? null : $this->repository->subtitle((int) $row['subtitle_id']);

        return [
            'id'       => (int) $row['id'],
            'status'   => $subtitle === null && $row['status'] === 'ready' ? 'failed' : $row['status'],
            'error'    => $row['error_code'],
            'subtitle' => $subtitle === null ? null : [
                'id'       => (int) $subtitle['id'],
                'language' => $subtitle['language'],
                'forced'   => false,
                'sdh'      => in_array($subtitle['is_sdh'], [true, 't', '1', 1], true),
                'format'   => $subtitle['format'],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    private function describe(PlayableFile $file, string $language, ?SubtitleProvider $provider, ?array $row): array
    {
        $has = false;

        foreach ($this->repository->subtitleLanguages($file->id) as $stored) {
            $has = $has || LanguageCodes::matches($stored, $language);
        }

        $status = 'idle';
        $error  = null;

        if ($row !== null) {
            $status = $row['status'];
            $error  = $row['error_code'];

            // A job that was lost (a restarted worker) must not leave a search pending for ever.
            if ($status === 'pending' && ! $this->queue->isActive(SearchSubtitlesJob::TYPE . ':' . $row['id'])) {
                $status = 'idle';
            }
        }

        $results = [];

        if ($status === 'ready' && is_array($decoded = json_decode((string) $row['results'], true))) {
            foreach ($decoded as $item) {
                if (is_array($item)) {
                    $candidate = SubtitleCandidate::fromArray($item);
                    $results[] = [
                        'id'               => $candidate->id(),
                        'release'          => $candidate->release,
                        'hearing_impaired' => $candidate->hearingImpaired,
                        'season'           => $candidate->season,
                        'episode'          => $candidate->episode,
                    ];
                }
            }
        }

        return [
            'file_id'      => $file->id,
            'language'     => $language,
            'configured'   => $provider !== null,
            'provider'     => $provider?->name(),
            'has_subtitle' => $has,
            'status'       => $status,
            'error'        => $error,
            'results'      => $results,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isUsable(array $row, bool $retry): bool
    {
        return match ($row['status']) {
            'ready'   => (int) $row['fetched_ago'] < $this->config->resultsCacheSeconds,
            // A person asking again is not held back by the memory of the failure.
            'failed'  => ! $retry && (int) $row['requested_ago'] < $this->config->failureCacheSeconds,
            // Still being looked for; a lost job is started again.
            'pending' => $this->queue->isActive(SearchSubtitlesJob::TYPE . ':' . $row['id']),
            default   => false,
        };
    }

    private function candidate(int $fileId, string $candidateId): ?SubtitleCandidate
    {
        foreach ($this->repository->readySearches($fileId) as $search) {
            foreach (json_decode((string) $search['results'], true) ?: [] as $item) {
                if (is_array($item)) {
                    $candidate = SubtitleCandidate::fromArray($item);

                    if ($candidate->id() === $candidateId) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    private function query(Actor $actor, PlayableFile $file, string $language): SubtitleQuery
    {
        $played = $this->catalog->playedBy($file->id)[0] ?? null;
        $titles = $played === null ? [] : $this->catalog->contexts($actor, [$played->titleId]);
        $found  = $played === null ? null : ($titles[$played->titleId] ?? null);

        if ($found === null || $found->top->name === '') {
            // Not recognized yet: there is nothing to look for.
            throw new SubtitleSearchException('not_recognized');
        }

        $episode = $found->title->episodeNumber;

        return new SubtitleQuery(
            $found->top->name,
            $found->top->releaseYear(),
            $episode === null ? null : $found->title->seasonNumber,
            $episode,
            $found->top->tmdbId,
            $language,
            basename($file->relativePath),
        );
    }

    private function language(Profile $profile, ?string $requested): string
    {
        $language = $requested ?? $profile->preferredSubtitleLang;

        if ($language === null || $language === '') {
            throw new SubtitleSearchException('language_required');
        }

        if (! in_array($language, $this->identity->subtitleLanguages, true)) {
            throw new SubtitleSearchException('language_unsupported');
        }

        return $language;
    }

    private function provider(): ?SubtitleProvider
    {
        return $this->providers->configured();
    }

    private function playable(Actor $actor, int $fileId): PlayableFile
    {
        try {
            return $this->files->find($actor, $fileId);
        } catch (LibraryException) {
            // Unknown, not shared with this account or disabled: the same answer.
            throw new SubtitleSearchException('not_found', 404);
        }
    }
}
