<?php

declare(strict_types=1);

namespace App\Debug;

use App\Filters\ApiCors;
use App\Support\Problem;
use CodeIgniter\Boot;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * What the framework raises past the controllers (an unknown API address, a wrong method, an
 * uncaught error) answers an API request as application/problem+json with the CORS headers,
 * like every refusal of the controllers and filters (docs/API.md "Conventions"). It never shows
 * the exception: the message, file and trace stay in the log. Other requests go to $fallback.
 */
final class ApiExceptionHandler implements ExceptionHandlerInterface
{
    public function __construct(private readonly ExceptionHandlerInterface $fallback)
    {
    }

    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode,
    ): void {
        if (! $request instanceof IncomingRequest || ! Problem::isApiRequest($request)) {
            $this->fallback->handle($exception, $request, $response, $statusCode, $exitCode);

            return;
        }

        self::fill($response, $statusCode)->send();

        if (ENVIRONMENT !== 'testing' && ! Boot::isWorkerMode()) {
            // @codeCoverageIgnoreStart
            exit($exitCode);
            // @codeCoverageIgnoreEnd
        }
    }

    /** The problem for a status the framework chose; a status outside 400 to 599 is a server error. */
    public static function fill(ResponseInterface $response, int $statusCode): ResponseInterface
    {
        $status = $statusCode >= 400 && $statusCode <= 599 ? $statusCode : 500;

        [$code, $detail] = match (true) {
            $status === 404 => ['not_found', lang('App.error.notFound')],
            $status < 500   => ['bad_request', lang('App.error.badRequest')],
            default         => ['server_error', lang('App.error.server')],
        };

        return ApiCors::allow(Problem::write($response, $status, $code, $detail));
    }
}
