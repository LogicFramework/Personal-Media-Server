<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use Modules\Identity\Services\Totp;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * TOTP against the published test vectors (RFC 6238 appendix B, RFC 4226 appendix D) and base32
 * against RFC 4648 §10.
 *
 * @internal
 */
final class TotpTest extends CIUnitTestCase
{
    /** @return iterable<string, array{string, int, string, string}> */
    public static function rfc6238(): iterable
    {
        $sha1   = '12345678901234567890';
        $sha256 = '12345678901234567890123456789012';
        $sha512 = '1234567890123456789012345678901234567890123456789012345678901234';

        $vectors = [
            [59, '94287082', '46119246', '90693936'],
            [1_111_111_109, '07081804', '68084774', '25091201'],
            [1_111_111_111, '14050471', '67062674', '99943326'],
            [1_234_567_890, '89005924', '91819424', '93441116'],
            [2_000_000_000, '69279037', '90698825', '38618901'],
            [20_000_000_000, '65353130', '77737706', '47863826'],
        ];

        foreach ($vectors as [$time, $one, $two, $five]) {
            yield 'sha1 ' . $time   => [$sha1, $time, 'sha1', $one];
            yield 'sha256 ' . $time => [$sha256, $time, 'sha256', $two];
            yield 'sha512 ' . $time => [$sha512, $time, 'sha512', $five];
        }
    }

    #[DataProvider('rfc6238')]
    public function testRfc6238Vectors(string $secret, int $time, string $algorithm, string $expected): void
    {
        $this->assertSame($expected, Totp::code($secret, Totp::step($time), 8, $algorithm));
    }

    public function testRfc4226SixDigitVectors(): void
    {
        $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];

        foreach ($expected as $counter => $code) {
            $this->assertSame($code, Totp::code('12345678901234567890', $counter), (string) $counter);
        }
    }

    public function testTheWindowIsOneStepEachWay(): void
    {
        $secret = random_bytes(20);
        $now    = 1_700_000_000;
        $step   = Totp::step($now);

        $this->assertSame($step, Totp::match($secret, Totp::code($secret, $step), $now));
        $this->assertSame($step - 1, Totp::match($secret, Totp::code($secret, $step - 1), $now));
        $this->assertSame($step + 1, Totp::match($secret, Totp::code($secret, $step + 1), $now));

        $twoBack = Totp::code($secret, $step - 2);
        $twoOn   = Totp::code($secret, $step + 2);

        // A code of two steps away could equal a nearer one by chance (1 in a million): only check when not.
        if (! in_array($twoBack, [Totp::code($secret, $step - 1), Totp::code($secret, $step), Totp::code($secret, $step + 1)], true)) {
            $this->assertNull(Totp::match($secret, $twoBack, $now));
        }

        if (! in_array($twoOn, [Totp::code($secret, $step - 1), Totp::code($secret, $step), Totp::code($secret, $step + 1)], true)) {
            $this->assertNull(Totp::match($secret, $twoOn, $now));
        }
    }

    public function testOnlySixDigitsAreCompared(): void
    {
        $this->assertNull(Totp::match('12345678901234567890', '', 59));
        $this->assertNull(Totp::match('12345678901234567890', '28708', 59));
        $this->assertNull(Totp::match('12345678901234567890', '2870820', 59));
        $this->assertNull(Totp::match('12345678901234567890', 'abcdef', 59));
    }

    public function testBase32FollowsRfc4648(): void
    {
        foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $encoded) {
            $this->assertSame($encoded, Totp::base32Encode((string) $plain));
            $this->assertSame((string) $plain, Totp::base32Decode($encoded));
        }

        $bytes = random_bytes(20);
        $this->assertSame($bytes, Totp::base32Decode(strtolower(chunk_split(Totp::base32Encode($bytes), 4, ' '))));

        $this->expectException(InvalidArgumentException::class);
        Totp::base32Decode('MZXW1');
    }

    public function testTheLinkNamesEveryParameter(): void
    {
        $uri = Totp::uri('PMS', 'boss@media.example', 'JBSWY3DPEHPK3PXP');

        $this->assertStringStartsWith('otpauth://totp/PMS:boss%40media.example?', $uri);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $this->assertSame(['secret' => 'JBSWY3DPEHPK3PXP', 'issuer' => 'PMS', 'algorithm' => 'SHA1', 'digits' => '6', 'period' => '30'], $query);
    }
}
