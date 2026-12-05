<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use Closure;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Playback\Config\Services;
use Throwable;

/**
 * Authorizes media requests. Nginx delivers the bytes (X-Accel-Redirect).
 */
class StreamController extends Controller
{
    private const HLS_FILE      = '/^(?:index\.m3u8|init\.mp4|seg\d{5}\.m4s)$/D';
    private const SUBTITLE_FILE = '/^([1-9]\d{0,17})\.vtt$/D';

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
            $grant = preg_match(self::HLS_FILE, $name) === 1 ? Services::grants()->authorize($token) : null;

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

            $uri = $cache->accelUri($subtitle);

            if ($uri !== null) {
                return $this->deliver($uri, 'text/vtt; charset=utf-8');
            }

            if ($subtitle['cache_status'] === 'failed') {
                return $this->response->setStatusCode(404);
            }

            $cache->request($subtitle);

            return $this->notReady();
        });
    }

    /**
     * Common CORS handling, preflight and error handling for streaming endpoints.
     *
     * @param Closure(): ResponseInterface $action
     */
    private function guarded(Closure $action): ResponseInterface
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
                ->setHeader('Access-Control-Allow-Methods', 'GET, HEAD, OPTIONS')
                ->setHeader('Access-Control-Allow-Headers', 'Range')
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
