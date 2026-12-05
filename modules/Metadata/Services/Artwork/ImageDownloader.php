<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;

/**
 * Fetches one picture from TMDB's image server, from a CLI worker. The API
 * credential is not sent there.
 */
class ImageDownloader
{
    public function __construct(
        private readonly CURLRequest $http,
        private readonly Metadata $config,
    ) {
    }

    /**
     * @param string $url built by MetadataProvider::imageUrl()
     *
     * @throws MetadataException
     */
    public function download(string $url): string
    {
        try {
            $response = $this->http->request('GET', $url, [
                'headers'         => ['Accept' => 'image/jpeg, image/png'],
                'connect_timeout' => $this->config->connectTimeoutSeconds,
                'timeout'         => $this->config->timeoutSeconds,
                'user_agent'      => 'PersonalMediaServer',
                'http_errors'     => false,
                'allow_redirects' => false,
                'verify'          => true,
                'debug'           => false,
            ]);
        } catch (HTTPException $e) {
            throw new ProviderUnavailableException('The TMDB image server is unreachable: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();

        if ($status === 429) {
            $wait = trim($response->getHeaderLine('Retry-After'));

            throw new RateLimitedException(ctype_digit($wait) ? (int) $wait : null);
        }

        if ($status === 408 || $status >= 500) {
            throw new ProviderUnavailableException("The TMDB image server failed with HTTP {$status}.");
        }

        if ($status === 404) {
            throw new NotFoundException('TMDB has no such picture.');
        }

        $body = (string) $response->getBody();

        if ($status !== 200 || strlen($body) > $this->config->maxImageBytes) {
            throw new InvalidResponseException("The TMDB image server sent an unusable answer (HTTP {$status}).");
        }

        return $body;
    }
}
