<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Library;

/**
 * Filters by what the files hold (BRW-05), within the libraries the account sees,
 * and a "last watched" order of any length (BRW-03).
 *
 * @internal
 */
final class StreamFiltersTest extends BrowseTestCase
{
    public function testMoviesAreFilteredByWhatOneOfTheirFilesHolds(): void
    {
        $amber = $this->filed('Amber', 3840, 1600, 'en');
        $birch = $this->filed('Birch', 1920, 800, 'ro');
        $cedar = $this->filed('Cedar', 720, 576, 'fr');
        $this->subtitle($amber['file'], ['relative_path' => 'Amber.ro.srt', 'language' => 'ro']);
        $this->subtitle($birch['file'], ['relative_path' => 'Birch.pt.srt', 'language' => 'pt-BR', 'source' => 'downloaded']);
        $this->watchAs($this->ana);

        foreach (
            [
                'movies?resolution=4k'                          => ['Amber'],
                'movies?resolution=1080p'                       => ['Birch'],
                'movies?resolution=sd'                          => ['Cedar'],
                'movies?resolution=720p'                        => [],
                'movies?audio_lang=ro'                          => ['Birch'],
                'movies?sub_lang=ro'                            => ['Amber'],
                'movies?sub_lang=pt'                            => ['Birch'],
                'movies?resolution=4k&sub_lang=ro&audio_lang=en' => ['Amber'],
                'movies?resolution=4k&audio_lang=ro'            => [],
                'movies?resolution=nonsense&audio_lang=%27'     => ['Amber', 'Birch', 'Cedar'],
            ] as $path => $expected
        ) {
            $this->assertSame($expected, $this->names($this->results($path)), $path);
        }

        // A second version does not lend its subtitles to the first one.
        $this->titles()->linkFile($this->mediaFile('Amber SD.mp4', [$this->picture(720, 576), $this->audio(1)]), [$amber['id']], 1, 'SD');
        $this->assertSame(['Amber', 'Cedar'], $this->names($this->results('movies?resolution=sd')));
        $this->assertSame([], $this->names($this->results('movies?resolution=sd&sub_lang=ro')));

        // A file that is gone offers nothing.
        $this->db->table('media_files')->where('id', $cedar['file'])->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00']);
        $this->assertSame([], $this->names($this->results('movies?audio_lang=fr')));
    }

    public function testShowsAreFilteredByTheirEpisodeFiles(): void
    {
        $show = $this->show('Going', ['1x1', '1x2']);
        $this->show('Other', ['1x1']);
        $this->subtitle($show['files']['1x2'], ['relative_path' => 'x.ro.srt', 'language' => 'ro']);
        $this->watchAs($this->ana);

        $this->assertSame(['Going'], $this->names($this->results('shows?sub_lang=ro')));
        $this->assertSame(['Going', 'Other'], $this->names($this->results('shows?resolution=1080p&audio_lang=en')));
        $this->assertSame([], $this->names($this->results('shows?resolution=4k')));
    }

    public function testChoicesAndMatchesStayWithinTheVisibleLibraries(): void
    {
        $this->filed('Amber', 1920, 1080, 'en');
        $secret = $this->filed('Dune', 3840, 2160, 'de', $this->bobs);
        $this->subtitle($secret['file'], ['relative_path' => 'Dune.es.srt', 'language' => 'es']);
        $this->watchAs($this->ana);

        $html = $this->page('movies');
        $this->assertStringContainsString('<option value="en" >', $html);
        $this->assertStringContainsString('<option value="1080p" >', $html);
        $this->assertStringNotContainsString('<option value="de"', $html);
        $this->assertStringNotContainsString('<option value="es"', $html);
        $this->assertStringNotContainsString('<option value="4k"', $html);

        foreach (['movies?resolution=4k', 'movies?audio_lang=de', "movies?sub_lang=es&library={$this->bobs->id}"] as $path) {
            $this->assertSame([], $this->names($this->results($path)), $path);
        }
    }

    public function testLastWatchedSortsMoreTitlesThanACompoundSelectHolds(): void
    {
        $file    = $this->mediaFile('shared.mp4');
        $profile = $this->profiles[(int) $this->ana->id]->id;
        $this->db->transStart();

        for ($i = 1; $i <= 620; $i++) {
            $id = $this->titles()->insert($this->films->id, TitleKind::Movie, "m{$i}", sprintf('Zeta %03d', $i), 2001);
            // Directly: linkFile() would take the file from the titles before.
            $this->db->table('title_files')->insert(['title_id' => $id, 'media_file_id' => $file]);
            $this->db->table('playback_progress')->insert([
                'profile_id'     => $profile,
                'title_id'       => $id,
                'position_ms'    => 200_000,
                'duration_ms'    => 600_000,
                'state'          => 'partial',
                'last_played_at' => gmdate('Y-m-d H:i:s', 1_700_000_000 + $i),
            ]);
        }

        $this->db->transComplete();
        $this->watchAs($this->ana);

        $this->assertSame(['Zeta 620', 'Zeta 619'], array_slice($this->names($this->results('movies?sort=played')), 0, 2));
        $this->assertSame(['Zeta 001', 'Zeta 002'], array_slice($this->names($this->results('movies?sort=played&reverse=1')), 0, 2));
    }

    /** @return array{id: int, file: int} a movie whose file has this picture and sound */
    private function filed(string $name, int $width, int $height, string $language, ?Library $library = null): array
    {
        $library ??= $this->films;
        $id   = $this->titles()->insert($library->id, TitleKind::Movie, strtolower($name), $name, 2001);
        $file = $this->mediaFile($name . '.mp4', [$this->picture($width, $height), ['language' => $language] + $this->audio(1)], $library);
        $this->titles()->linkFile($file, [$id], 1, null);

        return ['id' => $id, 'file' => $file];
    }

    /** @return array<string, mixed> */
    private function picture(int $width, int $height): array
    {
        return ['width' => $width, 'height' => $height] + $this->video();
    }
}
