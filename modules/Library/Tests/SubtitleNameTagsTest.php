<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Subtitles\SubtitleNameTags;

/**
 * @internal
 */
final class SubtitleNameTagsTest extends CIUnitTestCase
{
    /**
     * @dataProvider provideSuffix
     */
    public function testSuffix(string $suffix, ?string $language, bool $forced, bool $sdh): void
    {
        $tags = SubtitleNameTags::parse($suffix);

        $this->assertSame([$language, $forced, $sdh], [$tags->language, $tags->isForced, $tags->isSdh]);
    }

    /**
     * @return iterable<string, array{string, string|null, bool, bool}>
     */
    public static function provideSuffix(): iterable
    {
        $cases = [
            ''                       => [null, false, false],
            '.en'                    => ['en', false, false],
            '.eng'                   => ['en', false, false],
            '.English'               => ['en', false, false],
            '.EN.forced'             => ['en', true, false],
            '.forced.fre'            => ['fr', true, false],
            '.forced'                => [null, true, false],
            '.en.foreign'            => ['en', true, false],
            '.en.sdh'                => ['en', false, true],
            '.eng.cc'                => ['en', false, true],
            '.en.hi'                 => ['en', false, true],
            '.hi.en'                 => ['en', false, true],
            '.hi'                    => ['hi', false, false],
            '.hi.forced'             => ['hi', true, false],
            '.hin.sdh'               => ['hi', false, true],
            '.de.forced.sdh'         => ['de', true, true],
            '.pt-BR'                 => ['pt', false, false],
            '.pt_BR.forced'          => ['pt', true, false],
            '.pob'                   => ['pt', false, false],
            '.en-US.SDH'             => ['en', false, true],
            '.en_HI'                 => ['en', false, true],
            '.zh-Hans'               => ['zh', false, false],
            '.es-419'                => ['es', false, false],
            ' (Arabic)'              => ['ar', false, false],
            '.العربية'               => ['ar', false, false],
            '.Français'              => ['fr', false, false],
            '2_English'              => ['en', false, false],
            '3_English (SDH)'        => ['en', false, true],
            'English - Forced'       => ['en', true, false],
            '.en.Hearing Impaired'   => ['en', false, true],
            '.eng.hearing_impaired'  => ['en', false, true],
            '.und'                   => [null, false, false],
            '.2'                     => [null, false, false],
        ];

        foreach ($cases as $suffix => $expected) {
            yield "'{$suffix}'" => [(string) $suffix, ...$expected];
        }
    }
}
