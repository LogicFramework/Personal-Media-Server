<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use CodeIgniter\I18n\Time;
use SensitiveParameter;

/**
 * The value in /artwork/{value}: one picture, for one account, until a day
 * boundary 24 to 48 hours ahead, so that an app gets the same address all day
 * and can keep the picture. The address is its only credential. Without
 * encryption.key there are no addresses.
 */
final class ArtworkSignature
{
    private const SHAPE = '/^pmsa_([1-9]\d{0,17})_([1-9]\d{0,17})_([1-9]\d{0,11})_([0-9a-f]{64})$/D';
    private const DAY   = 86400;

    public function __construct(#[SensitiveParameter] private readonly string $key)
    {
    }

    public function sign(int $imageId, int $accountId): ?string
    {
        if ($this->key === '') {
            return null;
        }

        $expires = (intdiv(Time::now()->getTimestamp(), self::DAY) + 2) * self::DAY;

        return "pmsa_{$imageId}_{$accountId}_{$expires}_" . $this->mac($imageId, $accountId, $expires);
    }

    /**
     * @return array{image: int, account: int, expires: int}|null null for anything this server did not sign or no longer honors
     */
    public function verify(string $value): ?array
    {
        if ($this->key === '' || preg_match(self::SHAPE, $value, $part) !== 1) {
            return null;
        }

        $signed = ['image' => (int) $part[1], 'account' => (int) $part[2], 'expires' => (int) $part[3]];

        return hash_equals($this->mac($signed['image'], $signed['account'], $signed['expires']), $part[4])
            && $signed['expires'] > Time::now()->getTimestamp()
                ? $signed
                : null;
    }

    private function mac(int $imageId, int $accountId, int $expires): string
    {
        return hash_hmac('sha256', "artwork|{$imageId}|{$accountId}|{$expires}", $this->key);
    }
}
