<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use Config\App;
use CurlHandle;
use Modules\Metadata\Exceptions\InvalidResponseException;

/**
 * The framework's cURL client, which keeps the whole answer in memory, made to
 * give up on an answer larger than expected while it is still arriving.
 */
class BoundedCurlRequest extends CURLRequest
{
    private int $maxBytes = 0;

    public static function create(int $maxBytes): self
    {
        $app     = config(App::class);
        $request = new self($app, new URI(), new Response($app));

        $request->maxBytes = $maxBytes;

        return $request;
    }

    /**
     * @param array<int, mixed> $curlOptions
     *
     * @throws HTTPException
     * @throws InvalidResponseException
     */
    protected function sendRequest(array $curlOptions = []): string
    {
        $tooLarge = false;

        $curlOptions[CURLOPT_NOPROGRESS]       = false;
        $curlOptions[CURLOPT_XFERINFOFUNCTION] = function (CurlHandle $handle, int $expected, int $received) use (&$tooLarge): int {
            $tooLarge = max($expected, $received) > $this->maxBytes;

            // Anything but 0 stops the transfer.
            return $tooLarge ? 1 : 0;
        };

        try {
            return parent::sendRequest($curlOptions);
        } catch (HTTPException $e) {
            throw $tooLarge ? new InvalidResponseException('TMDB sent a larger answer than expected.') : $e;
        }
    }
}
