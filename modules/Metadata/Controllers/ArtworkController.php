<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;

/**
 * Pictures for apps and televisions, which cannot send a token with an image
 * request: /artwork/{value} is served without a sign-in, to the account the
 * value was signed for (ArtworkSignature). No session, cookie or header counts.
 * Refusals are returned rather than thrown, so that they carry the CORS header.
 */
class ArtworkController extends Controller
{
    public function show(string $value): ResponseInterface
    {
        $signed = service('artworkSignature')->verify($value);
        $file   = $signed === null ? null : service('artworkAccess')->forAccount($signed['account'], $signed['image']);

        if ($file === null) {
            return $this->response->setStatusCode(404);
        }

        // A copy must not outlive the address.
        $maxAge = min(86400, $signed['expires'] - Time::now()->getTimestamp());

        // setHeader() merges into the framework's default Cache-Control, so drop it first.
        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=' . $maxAge)
            ->setHeader('Content-Type', $file->contentType)
            ->setHeader('X-Accel-Redirect', $file->accelUri);
    }
}
