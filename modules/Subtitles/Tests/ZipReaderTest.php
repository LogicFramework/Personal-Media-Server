<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Services\ZipReader;
use Modules\Subtitles\Tests\Support\ZipBuilder;

/**
 * @internal
 */
final class ZipReaderTest extends CIUnitTestCase
{
    private const EXT = ['srt', 'vtt', 'ass', 'ssa'];

    public function testItReadsTheBestSubtitleAndOnlyKeepsAPlainName(): void
    {
        $zip = (new ZipBuilder())
            ->add('readme.txt', 'hello')
            ->add('../../etc/Movie (2020).ass', "[Script Info]\n")
            ->add('sub/Movie.2020.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n", method: 0)
            ->build();

        $file = (new ZipReader())->firstSubtitle($zip, self::EXT, 10, 1000);

        $this->assertSame('Movie.2020.srt', $file->name);
        $this->assertStringContainsString('Hi', $file->content);
    }

    public function testAnArchiveWithoutSubtitlesIsRefused(): void
    {
        $this->expectCode(SubtitleProviderException::NO_FILE, (new ZipBuilder())->add('a.nfo', 'x')->add('b.sub', 'y')->build());
    }

    public function testTheDeclaredSizeIsATrustedLimitNotAPromise(): void
    {
        // Inflates to more than it says.
        $this->expectCode(SubtitleProviderException::INVALID, (new ZipBuilder())->add('a.srt', str_repeat('A', 5000), declaredSize: 10)->build());
        // Declares more than it holds.
        $this->expectCode(SubtitleProviderException::INVALID, (new ZipBuilder())->add('a.srt', 'short', declaredSize: 500)->build());
        // The check sum does not fit.
        $this->expectCode(SubtitleProviderException::INVALID, (new ZipBuilder())->add('a.srt', 'text', declaredCrc: 1)->build());
    }

    public function testALargeSubtitleIsRefusedBeforeItIsInflated(): void
    {
        $zip = (new ZipBuilder())->add('a.srt', str_repeat('A', 5000))->build();

        $this->expectCode(SubtitleProviderException::INVALID, $zip, maxBytes: 4000);
    }

    public function testEncryptedUnsupportedAndTooManyEntriesAreRefused(): void
    {
        $this->expectCode(SubtitleProviderException::NO_FILE, (new ZipBuilder())->add('a.srt', 'x', flags: 1)->build());
        $this->expectCode(SubtitleProviderException::INVALID, (new ZipBuilder())->add('a.srt', 'x', method: 14)->build());

        $many = new ZipBuilder();

        for ($i = 0; $i < 11; $i++) {
            $many->add("f{$i}.txt", 'x');
        }

        $this->expectCode(SubtitleProviderException::INVALID, $many->build(), maxEntries: 10);
    }

    public function testGarbageIsNotAnArchive(): void
    {
        $this->expectCode(SubtitleProviderException::INVALID, 'this is not a zip file');
        $this->expectCode(SubtitleProviderException::INVALID, '');
        $this->expectCode(SubtitleProviderException::INVALID, substr((new ZipBuilder())->add('a.srt', 'text')->build(), 0, 40));
    }

    private function expectCode(string $code, string $zip, int $maxBytes = 1000, int $maxEntries = 10): void
    {
        try {
            (new ZipReader())->firstSubtitle($zip, self::EXT, $maxEntries, $maxBytes);
        } catch (SubtitleProviderException $e) {
            $this->assertSame($code, $e->errorCode);

            return;
        }

        $this->fail('The archive should have been refused.');
    }
}
