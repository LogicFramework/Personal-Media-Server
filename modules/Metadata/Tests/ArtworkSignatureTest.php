<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Encryption;
use Config\Services;
use Modules\Metadata\Services\Artwork\ArtworkSignature;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The value in the address of a picture is the only thing that says who asks,
 * so it must not be possible to make or change one without the key.
 *
 * @internal
 */
final class ArtworkSignatureTest extends CIUnitTestCase
{
    private const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

    protected function setUp(): void
    {
        parent::setUp();

        config(Encryption::class)->key = self::KEY;
        Services::resetSingle('artworkSignature');
        Time::setTestNow('2026-12-05 12:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        Time::setTestNow();
        Services::resetSingle('artworkSignature');

        parent::tearDown();
    }

    public function testTheValueSignsPictureAccountAndExpiry(): void
    {
        $expires = (int) strtotime('2026-12-07 00:00:00 UTC');
        $value   = $this->signature()->sign(5, 7);

        $this->assertSame("pmsa_5_7_{$expires}_" . hash_hmac('sha256', "artwork|5|7|{$expires}", self::KEY), $value);
        $this->assertSame(['image' => 5, 'account' => 7, 'expires' => $expires], $this->signature()->verify($value));
    }

    #[DataProvider('moments')]
    public function testExpiryIsADayBoundaryBetween24And48Hours(string $moment): void
    {
        Time::setTestNow($moment, 'UTC');
        $now     = Time::now()->getTimestamp();
        $expires = $this->signature()->verify((string) $this->signature()->sign(1, 2))['expires'];

        $this->assertSame(0, $expires % 86400);
        $this->assertGreaterThan(86400, $expires - $now);
        $this->assertLessThanOrEqual(172800, $expires - $now);
    }

    /** @return iterable<string, array{string}> */
    public static function moments(): iterable
    {
        yield 'start of a day' => ['2026-12-05 00:00:00'];
        yield 'end of a day' => ['2026-12-05 23:59:59'];
    }

    public function testTamperingAnyPartFails(): void
    {
        $value = (string) $this->signature()->sign(5, 7);
        [$prefix, $image, $account, $expires, $hmac] = explode('_', $value);
        $last = substr($hmac, -1) === '0' ? '1' : '0';

        foreach (
            [
            'image'         => [$prefix, '6', $account, $expires, $hmac],
            'account'       => [$prefix, $image, '8', $expires, $hmac],
            'expires'       => [$prefix, $image, $account, (string) ((int) $expires + 86400), $hmac],
            'signature'     => [$prefix, $image, $account, $expires, substr($hmac, 0, -1) . $last],
            'leading zero'  => [$prefix, '05', $account, $expires, $hmac],
            'prefix'        => ['pmsg', $image, $account, $expires, $hmac],
            'more'          => [$prefix, $image, $account, $expires, $hmac, 'x'],
            'less'          => [$prefix, $image, $account, $expires],
            'trailing line' => [$prefix, $image, $account, $expires, $hmac . "\n"],
            ] as $part => $changed
        ) {
            $this->assertNull($this->signature()->verify(implode('_', $changed)), $part);
        }
    }

    public function testAnotherKeyDoesNotVerify(): void
    {
        $value = (string) $this->signature()->sign(5, 7);

        $this->assertNull((new ArtworkSignature(str_repeat('x', 32)))->verify($value));
    }

    public function testExpiredFails(): void
    {
        $value   = (string) $this->signature()->sign(5, 7);
        $expires = $this->signature()->verify($value)['expires'];

        Time::setTestNow(Time::createFromTimestamp($expires - 1, 'UTC'));
        $this->assertNotNull($this->signature()->verify($value));

        Time::setTestNow(Time::createFromTimestamp($expires, 'UTC'));
        $this->assertNull($this->signature()->verify($value));
    }

    public function testNoKeyMeansNoAddress(): void
    {
        $value = (string) $this->signature()->sign(5, 7);

        config(Encryption::class)->key = '';
        Services::resetSingle('artworkSignature');
        $expires = $this->signatureExpiry();

        $this->assertNull($this->signature()->sign(5, 7));
        $this->assertNull($this->signature()->verify($value));
        // Anyone can compute this one.
        $this->assertNull($this->signature()->verify("pmsa_5_7_{$expires}_" . hash_hmac('sha256', "artwork|5|7|{$expires}", '')));
    }

    private function signature(): ArtworkSignature
    {
        return service('artworkSignature');
    }

    private function signatureExpiry(): int
    {
        return (int) strtotime('2026-12-07 00:00:00 UTC');
    }
}
