<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Subtitles\Http\CurlHttpClient;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Services\SubtitleStore;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Where downloaded files go, and which addresses may be fetched at all.
 *
 * @internal
 */
final class SubtitleStoreTest extends CIUnitTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir() . '/pms-subs-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/media', 0700, true);
        mkdir($this->base . '/store', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));

        parent::tearDown();
    }

    public function testAFileIsKeptByItsHashOutsideTheMediaRoot(): void
    {
        $kept = $this->store()->keep(new ProviderFile('Some Name.SRT', "1\n00:00:01,000 --> 00:00:02,000\nHi\n"));

        $this->assertSame('srt', $kept['format']);
        $this->assertMatchesRegularExpression('#^[0-9a-f]{2}/[0-9a-f]{64}\.srt$#', $kept['path']);
        $this->assertFileExists($this->base . '/store/' . $kept['path']);
        // Nothing arrives under the media root, and no name from the internet is used.
        $this->assertSame([], glob($this->base . '/media/*'));
        // The same content is the same file.
        $this->assertSame($kept, $this->store()->keep(new ProviderFile('other.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n")));
        $this->assertSame([], glob($this->base . '/store/*/*.tmp'));
    }

    public function testAStoreInsideOrAroundAMediaRootIsRefused(): void
    {
        foreach ([$this->base . '/media/subtitles', $this->base . '/media', $this->base] as $directory) {
            try {
                (new SubtitleStore($directory, [$this->base . '/media'], 1000))->keep(new ProviderFile('a.srt', 'text'));
                $this->fail('Refused: ' . $directory);
            } catch (SubtitleProviderException) {
                $this->assertDirectoryDoesNotExist($this->base . '/media/subtitles');
            }
        }
    }

    #[DataProvider('refused')]
    public function testWhatIsNotASmallTextSubtitleIsRefused(string $name, string $content): void
    {
        $this->expectException(SubtitleProviderException::class);

        $this->store(maxBytes: 100)->keep(new ProviderFile($name, $content));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'a program' => ['run.php', 'text'];
        yield 'no extension' => ['subtitle', 'text'];
        yield 'an image format' => ['a.sub', 'text'];
        yield 'empty' => ['a.srt', ''];
        yield 'too large' => ['a.srt', str_repeat('a', 101)];
        yield 'binary' => ['a.srt', "MZ\x00\x00binary"];
    }

    public function testUtf16WithAByteOrderMarkIsText(): void
    {
        $kept = $this->store()->keep(new ProviderFile('a.srt', "\xFF\xFE" . mb_convert_encoding("1\n", 'UTF-16LE')));

        $this->assertSame('srt', $kept['format']);
    }

    public function testDiscardOnlyRemovesWhatItNamedItself(): void
    {
        $kept = $this->store()->keep(new ProviderFile('a.srt', 'text'));
        file_put_contents($this->base . '/store/keep.txt', 'x');

        $this->store()->discard('../keep.txt');
        $this->assertFileExists($this->base . '/store/keep.txt');

        $this->store()->discard($kept['path']);
        $this->assertFileDoesNotExist($this->base . '/store/' . $kept['path']);
    }

    #[DataProvider('addresses')]
    public function testOnlyTheProviderHostsOverHttpsAreFetched(string $url): void
    {
        try {
            (new CurlHttpClient(['api.subdl.com', 'dl.subdl.com'], 1.0, 1.0))->get($url, [], 1000);
            $this->fail('Refused: ' . $url);
        } catch (HttpException $e) {
            $this->assertSame(HttpException::FORBIDDEN, $e->reason);
            $this->assertStringNotContainsString('127.0.0.1', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addresses(): iterable
    {
        yield 'plain http' => ['http://api.subdl.com/api/v1/subtitles'];
        yield 'another host' => ['https://evil.example/subtitle/1.zip'];
        yield 'a look-alike' => ['https://api.subdl.com.evil.example/x'];
        yield 'user information' => ['https://api.subdl.com@127.0.0.1/x'];
        yield 'a port' => ['https://dl.subdl.com:8443/x'];
        yield 'the loopback' => ['https://127.0.0.1/x'];
        yield 'the metadata service' => ['https://169.254.169.254/latest/meta-data'];
        yield 'a file' => ['file:///etc/passwd'];
        yield 'nothing' => [''];
    }

    private function store(int $maxBytes = 1000): SubtitleStore
    {
        return new SubtitleStore($this->base . '/store', [$this->base . '/media'], $maxBytes);
    }
}
