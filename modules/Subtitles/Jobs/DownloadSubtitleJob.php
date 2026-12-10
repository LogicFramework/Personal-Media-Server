<?php

declare(strict_types=1);

namespace Modules\Subtitles\Jobs;

use Config\Pms;
use Modules\Jobs\Services\Exceptions\JobInterrupted;
use Modules\Jobs\Services\Exceptions\JobPostponed;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\Exceptions\ReservationLost;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Playback\Jobs\ConvertSubtitleJob;
use Modules\Subtitles\Config\Services;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Throwable;

/**
 * The "download_subtitle" job: fetches the chosen subtitle, keeps it in the
 * application's storage, adds it to the file's subtitles and converts it to
 * WebVTT at once, so that what cannot be read is refused here and never shown
 * as a choice. Payload: download_id.
 */
final class DownloadSubtitleJob implements JobHandler
{
    public const TYPE = 'download_subtitle';

    public function handle(array $payload, JobContext $context): void
    {
        $id = $payload['download_id'] ?? null;

        if (! is_int($id)) {
            throw new PermanentJobFailure('Invalid subtitle download payload.');
        }

        $repository = Services::subtitleSearchRepository();
        $download   = $repository->download($id);

        if ($download === null || $download['status'] !== 'queued') {
            return;
        }

        $store    = Services::subtitleStore();
        $stored   = null;
        $subtitle = null;

        try {
            $provider = Services::subtitleProviders()->named((string) $download['provider']);

            $candidate = SubtitleCandidate::fromArray(json_decode((string) $download['candidate'], true) ?: []);
            $file      = ($provider ?? throw new SubtitleProviderException(SubtitleProviderException::NOT_CONFIGURED))->download($candidate);
            $context->heartbeat();

            $stored   = $store->keep($file);
            $subtitle = $repository->addDownloaded(
                (int) $download['media_file_id'],
                $stored['path'],
                $stored['format'],
                (string) $download['language'],
                $candidate->hearingImpaired,
            );

            // Reads, decodes and cleans the text; refuses what holds no cues.
            (new ConvertSubtitleJob())->handle(['subtitle_id' => $subtitle], $context);
        } catch (SubtitleProviderException $e) {
            // Raised by the provider or by the store, both before anything was kept.
            $this->fail($id, $e->errorCode, null, null);

            return;
        } catch (PermanentJobFailure $e) {
            log_message('warning', 'Downloaded subtitle {id} could not be converted: {reason}', ['id' => $id, 'reason' => $e->getMessage()]);
            $this->fail($id, 'invalid_subtitle', $subtitle, $stored === null ? null : $stored['path']);

            return;
        } catch (JobInterrupted | JobPostponed | ReservationLost $e) {
            // The queue runs the job again: the download is still waiting for it.
            throw $e;
        } catch (Throwable $e) {
            // A full disk or a bug: the page must not wait for a job that is gone.
            $this->fail($id, 'interrupted', $subtitle, $stored === null ? null : $stored['path']);

            throw $e;
        }

        $repository->completeDownload($id, $subtitle);
    }

    private function fail(int $id, string $code, ?int $subtitleId, ?string $storedPath): void
    {
        $repository = Services::subtitleSearchRepository();

        if ($subtitleId !== null) {
            $repository->deleteSubtitle($subtitleId);
        }

        if ($storedPath !== null && ! $repository->isStored($storedPath)) {
            Services::subtitleStore()->discard($storedPath);
        }

        $repository->failDownload($id, $code);
        log_message('warning', 'Subtitle download {id} failed: {code}.', ['id' => $id, 'code' => $code]);
    }
}
