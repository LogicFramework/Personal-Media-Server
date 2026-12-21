<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Playback\Services\Captions\SubtitleDecoder;
use Modules\Playback\Services\Captions\SubtitleException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class SubtitleDecoderTest extends CIUnitTestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function legacyProvider(): iterable
    {
        yield 'Arabic' => ['ar', 'CP1256', 'مرحبا بالعالم'];
        yield 'Persian' => ['per', 'CP1256', 'سلام دنيا'];
        yield 'Russian' => ['rus', 'CP1251', 'Привет, мир'];
        yield 'Greek' => ['el', 'CP1253', 'Καλημέρα κόσμε'];
        yield 'Hebrew' => ['heb', 'CP1255', 'שלום עולם'];
        yield 'Thai' => ['th', 'CP874', 'สวัสดีชาวโลก'];
        yield 'Japanese' => ['ja', 'CP932', 'こんにちは世界'];
        yield 'Korean' => ['kor', 'CP949', '안녕하세요'];
        yield 'Chinese simplified' => ['chi', 'GB18030', '你好世界'];
        yield 'Chinese traditional' => ['zh-TW', 'CP950', '你好世界'];
        yield 'Polish' => ['pl', 'CP1250', 'Zażółć gęślą jaźń'];
        yield 'Turkish' => ['tur', 'CP1254', 'Işık ağacı'];
        yield 'French' => ['fre', 'CP1252', 'Déjà vu, « très » bien'];
    }

    #[DataProvider('legacyProvider')]
    public function testLegacyEncodingIsChosenByLanguage(string $language, string $encoding, string $line): void
    {
        $decoded = (new SubtitleDecoder())->decode($this->encode($this->srt($line), $encoding), 'srt', $language);

        $this->assertSame($this->srt($line), $decoded->text);
        $this->assertSame($encoding, $decoded->encoding);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unicodeProvider(): iterable
    {
        yield 'UTF-8' => ['UTF-8', ''];
        yield 'UTF-8 with mark' => ['UTF-8', "\xEF\xBB\xBF"];
        yield 'UTF-16LE with mark' => ['UTF-16LE', "\xFF\xFE"];
        yield 'UTF-16BE with mark' => ['UTF-16BE', "\xFE\xFF"];
        yield 'UTF-16LE without mark' => ['UTF-16LE', ''];
        yield 'UTF-16BE without mark' => ['UTF-16BE', ''];
        yield 'UTF-32LE with mark' => ['UTF-32LE', "\xFF\xFE\x00\x00"];
    }

    #[DataProvider('unicodeProvider')]
    public function testUnicodeNeedsNoLanguage(string $encoding, string $mark): void
    {
        $text = $this->srt('مرحبا Привет こんにちは 😀');

        // A misleading language must not override what the bytes show.
        $decoded = (new SubtitleDecoder())->decode($mark . $this->encode($text, $encoding), 'srt', 'el');

        $this->assertSame($text, $decoded->text);
        $this->assertSame($encoding, $decoded->encoding);
    }

    public function testExplicitEncodingWins(): void
    {
        $text    = $this->srt('Привет');
        $decoded = (new SubtitleDecoder())->decode($this->encode($text, 'KOI8-R'), 'srt', 'ru', 'koi8-r');

        $this->assertSame($text, $decoded->text);
    }

    public function testWesternTextWithoutLanguageIsAssumed(): void
    {
        $text    = $this->srt('She said the café was already closed for the day.');
        $decoded = (new SubtitleDecoder())->decode($this->encode($text, 'CP1252'), 'srt');

        $this->assertSame($text, $decoded->text);
        $this->assertSame('assumed Western European', $decoded->reason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownProvider(): iterable
    {
        yield 'Arabic' => ['CP1256'];
        yield 'Cyrillic' => ['CP1251'];
        yield 'Japanese' => ['CP932'];
    }

    #[DataProvider('unknownProvider')]
    public function testOtherScriptsWithoutLanguageAreRefused(string $encoding): void
    {
        $line = ['CP1256' => 'مرحبا بالعالم', 'CP1251' => 'Привет, мир', 'CP932' => 'こんにちは世界'][$encoding];

        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode($this->encode($this->srt('<font color="#ffffff">' . $line . '</font>'), $encoding), 'srt');
    }

    public function testAssHeadersDoNotHideTheScriptOfTheDialogue(): void
    {
        $ass = "[Script Info]\nTitle: " . str_repeat('plain header text ', 50) . "\n[Events]\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Привет, мир\n";

        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode($this->encode($ass, 'CP1251'), 'ass');
    }

    public function testDamagedUtf8IsNotMistakenForACodePage(): void
    {
        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode($this->srt(str_repeat('é à ü ', 10) . "\xFF"), 'srt', 'fr');
    }

    public function testBytesInvalidInTheChosenCodePageAreRefused(): void
    {
        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode($this->srt("abc \x81\xD2 def"), 'srt', 'el');
    }

    public function testBinaryDataIsRefused(): void
    {
        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode("PK\x03\x04\x00\x00binary data here", 'srt', 'en');
    }

    public function testEncodingNameCannotCarryIconvSuffixes(): void
    {
        $this->expectException(SubtitleException::class);
        (new SubtitleDecoder())->decode('text', 'srt', null, 'UTF-8//IGNORE');
    }

    private function srt(string $line): string
    {
        return "1\n00:00:01,000 --> 00:00:02,000\n{$line}\n";
    }

    private function encode(string $text, string $encoding): string
    {
        $bytes = iconv('UTF-8', $encoding, $text);
        $this->assertIsString($bytes);

        return $bytes;
    }
}
