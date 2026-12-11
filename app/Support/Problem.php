<?php

declare(strict_types=1);

namespace App\Support;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * API errors as application/problem+json (docs/API.md).
 */
final class Problem
{
    public static function isApiRequest(IncomingRequest $request): bool
    {
        $path = trim($request->getPath(), '/');

        return $path === 'api' || str_starts_with($path, 'api/');
    }

    /**
     * @param array<string, string> $errors Messages keyed by field name
     * @param array<string, mixed>  $extra  further members of the body; the standard ones win
     */
    public static function response(int $status, string $code, string $detail, array $errors = [], array $extra = []): ResponseInterface
    {
        return service('response', null, false)
            ->setStatusCode($status)
            ->setBody((string) json_encode([
                'type'   => 'about:blank',
                'title'  => lang('App.error.title'),
                'status' => $status,
                'code'   => $code,
                'detail' => $detail,
                'errors' => (object) $errors,
            ] + $extra, JSON_THROW_ON_ERROR))
            ->setHeader('Content-Type', 'application/problem+json; charset=UTF-8')
            ->setHeader('Cache-Control', 'no-store');
    }
}
