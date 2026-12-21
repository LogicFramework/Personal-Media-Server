<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Identity\Services\Profile;
use Modules\Playback\Services\Decision\PreferredTracks;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which tracks a profile starts with (docs/UI-UX.md, Player).
 *
 * @internal
 */
final class PreferredTracksTest extends CIUnitTestCase
{
    private const STREAMS = [
        ['stream_index' => 0, 'kind' => 'video', 'language' => 'rum', 'is_default' => true],
        ['stream_index' => 1, 'kind' => 'audio', 'language' => 'eng', 'is_default' => false],
        ['stream_index' => 2, 'kind' => 'audio', 'language' => 'jpn', 'is_default' => true],
        ['stream_index' => 3, 'kind' => 'audio', 'language' => 'ro', 'is_default' => false],
    ];

    private const SUBTITLES = [
        ['id' => 1, 'language' => 'rum', 'is_forced' => false, 'is_sdh' => true],
        ['id' => 2, 'language' => 'ron', 'is_forced' => true, 'is_sdh' => false],
        ['id' => 3, 'language' => 'ro', 'is_forced' => false, 'is_sdh' => false],
        ['id' => 4, 'language' => 'ja', 'is_forced' => true, 'is_sdh' => false],
        ['id' => 5, 'language' => 'en', 'is_forced' => false, 'is_sdh' => false],
    ];

    /** @return iterable<string, array{?string, ?int}> */
    public static function audioChoices(): iterable
    {
        yield 'no preference' => [null, null];

        yield 'the default is already in it' => ['ja', null];

        yield 'another track, three-letter code' => ['en', 1];

        yield 'two-letter code in the file' => ['ro', 3];

        yield 'no such track' => ['fr', null];
    }

    #[DataProvider('audioChoices')]
    public function testAnAudioTrackIsNamedOnlyWhenTheDefaultIsInAnotherLanguage(?string $wanted, ?int $index): void
    {
        $this->assertSame($index, PreferredTracks::audio($this->profile($wanted), self::STREAMS));
        $this->assertNull(PreferredTracks::audio($this->profile($wanted), []));
    }

    /** @return iterable<string, array{string, ?string, ?int, ?int}> */
    public static function subtitleChoices(): iterable
    {
        yield 'off' => ['off', 'ro', null, null];

        yield 'always: the plain full one' => ['always', 'ro', null, 3];

        yield 'always without a language' => ['always', null, null, null];

        yield 'always in a language the file lacks' => ['always', 'fr', null, null];

        yield 'forced in the subtitle language' => ['forced', 'ro', null, 2];

        yield 'forced for the language heard' => ['forced', null, null, 4];

        yield 'forced for the chosen audio, which has none' => ['forced', null, 1, null];
    }

    #[DataProvider('subtitleChoices')]
    public function testTheSubtitleFollowsTheModeAndLanguage(string $mode, ?string $language, ?int $audio, ?int $id): void
    {
        $this->assertSame($id, PreferredTracks::subtitle($this->profile(null, $language, $mode), self::STREAMS, self::SUBTITLES, static fn (): bool => true, $audio));
    }

    public function testWhatCannotBeShownIsNotChosen(): void
    {
        $profile = $this->profile(null, 'ro', 'always');
        $without = static fn (array $row): bool => $row['id'] !== 3;

        $this->assertSame(1, PreferredTracks::subtitle($profile, self::STREAMS, self::SUBTITLES, $without, null));
        $this->assertNull(PreferredTracks::subtitle($profile, self::STREAMS, self::SUBTITLES, static fn (): bool => false, null));
    }

    private function profile(?string $audio, ?string $subtitle = null, string $mode = 'off'): Profile
    {
        return new Profile(1, 1, 'Main', 'fox', 'en', $audio, $subtitle, $mode, 'grid', true);
    }
}
