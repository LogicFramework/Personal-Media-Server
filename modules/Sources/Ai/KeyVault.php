<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

use CodeIgniter\Encryption\EncrypterInterface;
use Throwable;

/**
 * Keys at rest, encrypted with the installation's `encryption.key`. A key can be
 * put in and used, never read back out through a page or an API; a backup without
 * the `.env` of the installation cannot decrypt it.
 */
final class KeyVault
{
    public function __construct(private readonly EncrypterInterface $encrypter)
    {
    }

    public function seal(string $key): string
    {
        return base64_encode($this->encrypter->encrypt($key));
    }

    /**
     * @throws AiException NOT_CONFIGURED when the stored key cannot be decrypted (the installation key changed)
     */
    public function open(string $sealed): string
    {
        try {
            return $this->encrypter->decrypt((string) base64_decode($sealed, true));
        } catch (Throwable) {
            throw new AiException(AiException::NOT_CONFIGURED, 'The stored API key cannot be read with this installation key.');
        }
    }
}
