<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

/**
 * Who can reach this server, read from how it was started, and the public certificate
 * of its own authority for the devices that have to trust it. It changes nothing.
 */
class Reachability
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly bool $ownAuthority,
        private readonly string $rootCertificateFile,
    ) {
    }

    /**
     * @return 'local'|'own-authority'|'public'
     */
    public function mode(): string
    {
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);

        if ($host === 'localhost' || str_starts_with($host, '127.')) {
            return 'local';
        }

        return $this->ownAuthority ? 'own-authority' : 'public';
    }

    /** The address devices use, as the server was told it. */
    public function address(): string
    {
        return $this->baseUrl;
    }

    /**
     * The root certificate of the server's own authority: the public part, which devices
     * install. Null without that authority, or while the file is not there yet.
     */
    public function rootCertificate(): ?string
    {
        if ($this->mode() !== 'own-authority' || ! is_file($this->rootCertificateFile) || ! is_readable($this->rootCertificateFile)) {
            return null;
        }

        $pem = (string) file_get_contents($this->rootCertificateFile);

        // A certificate and nothing else, whatever the path points at.
        return preg_match('/\A\s*-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----\s*\z/', $pem) === 1 ? $pem : null;
    }
}
