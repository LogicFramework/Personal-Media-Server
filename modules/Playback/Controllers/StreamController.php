<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use App\Support\Demo;
use App\Support\Problem;
use Closure;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Captions\SubtitleCache;
use Modules\Playback\Services\Captions\SubtitleMarkup;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\PlaybackException;
use Throwable;

/**
 * Authorizes media requests. Nginx delivers the bytes (X-Accel-Redirect).
 */
class StreamController extends Controller
{
    private const PLAYER_STATES = ['playing', 'paused', 'ended'];
    private const HLS_FILE      = '/^(?:index\.m3u8|init\.mp4|seg\d{5}\.m4s)$/D';
    private const SUBTITLE_FILE = '/^([1-9]\d{0,17})\.(vtt|ass)$/D';
    private const MAX_OFFSET_MS = 604_800_000;

    public function file(string $token): ResponseInterface
    {
        return $this->guarded(function () use ($token): ResponseInterface {
            $file = Services::grants()->resolve($token);

            // Unknown, expired, revoked and missing all look the same to the caller.
            return $file === null
                ? $this->response->setStatusCode(404)
                : $this->deliver($file->accelUri(), $file->contentType());
        });
    }

    public function hls(string $token, string $name): ResponseInterface
    {
        return $this->guarded(function () use ($token, $name): ResponseInterface {
            // The demo has no streams: one left from before must not be woken or served.
            $grant = ! Demo::on() && preg_match(self::HLS_FILE, $name) === 1 ? Services::grants()->authorize($token) : null;

            if ($grant === null || $grant->mode === 'direct' || in_array($grant->status, ['failed', 'stopped'], true)) {
                return $this->response->setStatusCode(404);
            }

            if ($grant->status === 'idle') {
                Services::grants()->wake($grant->id);

                return $this->notReady();
            }

            if ($grant->status === 'created') {
                return $this->notReady();
            }

            $cache = Services::hlsCache();

            if (! is_file($cache->directory($grant->id, $grant->generation) . '/' . $name)) {
                return $name === 'index.m3u8' ? $this->notReady() : $this->response->setStatusCode(404);
            }

            return $this->deliver($cache->accelUri($grant->id, $grant->generation, $name), match (pathinfo($name, PATHINFO_EXTENSION)) {
                'm3u8'  => 'application/vnd.apple.mpegurl',
                'mp4'   => 'video/mp4',
                default => 'video/iso.segment',
            });
        });
    }

    public function subtitle(string $token, string $name): ResponseInterface
    {
        return $this->guarded(function () use ($token, $name): ResponseInterface {
            $grant = preg_match(self::SUBTITLE_FILE, $name, $match) === 1 ? Services::grants()->authorize($token) : null;

            // Trial grants of the command line have no scanned file, so no subtitles.
            if ($grant?->mediaFileId === null) {
                return $this->response->setStatusCode(404);
            }

            $subtitle = service('mediaDetails')->subtitle((int) $match[1]);
            $cache    = Services::subtitleCache();

            // A grant covers the subtitles of its own file only.
            if (
                $subtitle === null || (int) $subtitle['media_file_id'] !== $grant->mediaFileId
                || ! $cache->isDeliverable($subtitle, $grant->file->relativePath)
            ) {
                return $this->response->setStatusCode(404);
            }

            if ($match[2] === 'ass') {
                return $this->styledSubtitle($subtitle, $grant->file->relativePath);
            }

            // A television plays a stream that starts part way through and cannot move
            // the cues itself, as the web player does: it asks for them moved.
            $offset = $this->request->getGet('offset_ms') ?? '0';

            if (! is_string($offset) || preg_match('/^\d{1,9}$/D', $offset) !== 1 || (int) $offset > self::MAX_OFFSET_MS) {
                return $this->response->setStatusCode(404);
            }

            $uri = $cache->accelUri($subtitle);

            if ($uri !== null) {
                if ((int) $offset === 0) {
                    return $this->deliver($uri, 'text/vtt; charset=utf-8');
                }

                // Small text (a few MiB at most), read from the application's own cache.
                return $this->response
                    ->setHeader('Content-Type', 'text/vtt; charset=utf-8')
                    ->setBody(SubtitleMarkup::shiftWebVtt((string) file_get_contents((string) $cache->path($subtitle)), (int) $offset));
            }

            if ($subtitle['cache_status'] === 'failed') {
                return $this->response->setStatusCode(404);
            }

            $cache->request($subtitle);

            return $this->notReady();
        });
    }

    /**
     * The ASS text of an ASS/SSA subtitle, converted to UTF-8 by the same worker job as
     * its WebVTT, for the web player to draw with its styles. Always in file time:
     * the player moves it itself, and a television gets the WebVTT.
     *
     * @param array<string, mixed> $subtitle
     */
    private function styledSubtitle(array $subtitle, string $videoPath): ResponseInterface
    {
        $cache = Services::subtitleCache();

        if (! $cache->isStyled($subtitle, $videoPath) || $this->request->getGet('offset_ms') !== null) {
            return $this->response->setStatusCode(404);
        }

        $styled = $cache->styled($subtitle);

        if ($styled !== null) {
            return $styled[1] > SubtitleCache::MAX_STYLED_BYTES
                ? $this->response->setStatusCode(404)
                : $this->deliver($styled[0], 'text/x-ssa; charset=utf-8');
        }

        if ($subtitle['cache_status'] === 'failed') {
            return $this->response->setStatusCode(404);
        }

        // Not converted yet, or converted before the ASS was kept beside the WebVTT.
        $cache->request($subtitle);

        return $this->notReady();
    }

    /** A sheet of the seek-bar pictures of the grant's own file. */
    public function thumbnail(string $token, string $name): ResponseInterface
    {
        return $this->guarded(function () use ($token, $name): ResponseInterface {
            $grant = Services::grants()->authorize($token, false);
            $uri   = $grant?->mediaFileId === null ? null : service('mediaThumbnails')->sheetUri($grant->mediaFileId, $name);

            return $uri === null ? $this->response->setStatusCode(404) : $this->deliver($uri, 'image/jpeg');
        });
    }

    /** The picture a television shows for the title of a cast session. */
    public function poster(string $token): ResponseInterface
    {
        return $this->guarded(function () use ($token): ResponseInterface {
            $grant = Services::grants()->authorize($token, false);

            if ($grant?->target !== 'cast' || $grant->userId === null || $grant->profileId === null || $grant->mediaFileId === null) {
                return $this->response->setStatusCode(404);
            }

            $account = auth()->getProvider()->findById($grant->userId);
            $picture = $account === null ? null : Services::castMetadata()
                ->of(PlaybackAccess::actor($account), $grant->profileId, $grant->mediaFileId, '')['picture'];

            return $picture === null
                ? $this->response->setStatusCode(404)
                : $this->deliver($picture->accelUri, $picture->contentType);
        });
    }

    /**
     * The position a player has reached, stored for the profile of the grant
     * (docs/API.md, Streaming). The body is JSON.
     */
    public function progress(string $token): ResponseInterface
    {
        return $this->guarded(function () use ($token): ResponseInterface {
            $body     = json_decode((string) $this->request->getBody(), true);
            $position = is_array($body) ? ($body['position_ms'] ?? null) : null;
            $state    = is_array($body) ? ($body['state'] ?? null) : null;
            $release  = is_array($body) ? ($body['release'] ?? false) : false;
            // A paused or leaving player must not hold a stream and its FFmpeg process for hours.
            $grant = Services::grants()->authorize($token, $state !== 'paused' && $release !== true);

            // Trial grants of the command line belong to no profile.
            if ($grant?->profileId === null || $grant->mediaFileId === null) {
                return $this->response->setStatusCode(404);
            }

            $invalid = match (true) {
                ! is_int($position) || $position < 0             => 'position_ms',
                ! in_array($state, self::PLAYER_STATES, true) => 'state',
                ! is_bool($release)                              => 'release',
                default                                          => null,
            };

            if ($invalid !== null) {
                $problem = PlaybackException::invalid($invalid);

                // A response of its own, so the header set for all of them is missing.
                return Problem::response($problem->status, $problem->errorCode, $problem->getMessage(), $problem->errors)
                    ->setHeader('Access-Control-Allow-Origin', '*');
            }

            // Visitors of the demo share one account: what one watched is not kept for the next.
            if (! Demo::on()) {
                service('watchProgress')->report($grant->profileId, $grant->mediaFileId, $position, $state === 'ended', $grant->target);
            }

            // One request for both: a separate stop could overtake the last report.
            if ($release) {
                Services::grants()->release($grant->id, $this->request->getIPAddress());
            }

            return $this->response->setStatusCode(204);
        }, 'POST');
    }

    /**
     * Common CORS handling, preflight and error handling for streaming endpoints.
     *
     * @param Closure(): ResponseInterface $action
     * @param string                       $methods allowed besides OPTIONS
     */
    private function guarded(Closure $action, string $methods = 'GET, HEAD'): ResponseInterface
    {
        // Cast receivers fetch from another origin and send no credentials.
        // setHeader() merges into the framework's default Cache-Control, so drop it first.
        $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Access-Control-Allow-Origin', '*')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setContentType('text/plain');

        if (strtoupper($this->request->getMethod()) === 'OPTIONS') {
            return $this->response
                ->setStatusCode(204)
                ->setHeader('Access-Control-Allow-Methods', $methods . ', OPTIONS')
                // The three headers Google's sender documentation asks for.
                ->setHeader('Access-Control-Allow-Headers', $methods === 'POST' ? 'Content-Type' : 'Content-Type, Accept-Encoding, Range')
                ->setHeader('Access-Control-Max-Age', '600');
        }

        try {
            return $action();
        } catch (Throwable $e) {
            log_message('error', 'Playback authorization failed: ' . $e::class . ': ' . $e->getMessage());

            return $this->response->setStatusCode(500);
        }
    }

    private function deliver(string $accelUri, string $contentType): ResponseInterface
    {
        return $this->response
            ->setHeader('Content-Type', $contentType)
            ->setHeader('X-Accel-Redirect', $accelUri);
    }

    private function notReady(): ResponseInterface
    {
        return $this->response->setStatusCode(503)->setHeader('Retry-After', '1');
    }
}
