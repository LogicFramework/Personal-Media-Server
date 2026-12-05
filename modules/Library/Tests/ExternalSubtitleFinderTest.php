<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Subtitles\ExternalSubtitle;
use Modules\Library\Subtitles\ExternalSubtitleFinder;
use Modules\Library\Subtitles\SubtitleDiscoveryException;
use Modules\Library\Subtitles\SubtitleFormat;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * @internal
 */
final class ExternalSubtitleFinderTest extends CIUnitTestCase
{
    private TemporaryDirectory $media;

    protected function setUp(): void
    {
        parent::setUp();
        $this->media = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->media->remove();
        parent::tearDown();
    }

    public function testFindsSubtitlesByBaseNameWithoutWritingAnything(): void
    {
        $video = $this->media->file('Silent Orchard (1998).mkv');

        foreach ([
            'Silent Orchard (1998).srt',
            'silent orchard (1998).EN.forced.SRT',
            'Silent Orchard (1998).de.sdh.ass',
            'Silent Orchard (1998).fr.vtt',
            'Silent Orchard (1998) - Spanish.ssa',
            'Silent Orchard (1998).nl.sup',
            'Silent Orchard (1998).it.idx',
            'Silent Orchard (1998).it.sub',
            // None of these belong or are supported.
            'Silent Orchard (1998).sv.sub',
            'Silent Orchard (1998).da.idx',
            'Silent Orchard (1998).nfo',
            'Silent Orchard (1998)extra.en.srt',
            'Silent Orchard (1998) Making Of.srt',
            '.Silent Orchard (1998).en.srt',
            'Another Film.en.srt',
        ] as $name) {
            $this->media->file($name, 'x');
        }

        $before = $this->media->snapshot();
        $found  = (new ExternalSubtitleFinder())->find($video);

        $this->assertSame($before, $this->media->snapshot());
        $this->assertSame([
            'Silent Orchard (1998) - Spanish.ssa'  => ['ssa', 'es', false, false],
            'Silent Orchard (1998).de.sdh.ass'     => ['ass', 'de', false, true],
            'Silent Orchard (1998).fr.vtt'         => ['vtt', 'fr', false, false],
            'Silent Orchard (1998).it.idx'         => ['vobsub', 'it', false, false],
            'Silent Orchard (1998).nl.sup'         => ['pgs', 'nl', false, false],
            'Silent Orchard (1998).srt'            => ['srt', null, false, false],
            'silent orchard (1998).EN.forced.SRT'  => ['srt', 'en', true, false],
        ], $this->summarize($found));
    }

    public function testSubtitleGoesToTheVideoWithTheLongestMatchingName(): void
    {
        $first  = $this->media->file('Ember.mkv');
        $second = $this->media->file('Ember 2.mkv');
        $this->media->file('Ember.en.srt');
        $this->media->file('Ember 2.en.srt');
        $this->media->file('Ember 2.srt');

        $finder = new ExternalSubtitleFinder();

        $this->assertSame(['Ember.en.srt'], array_column($finder->find($first), 'relativePath'));
        $this->assertSame(['Ember 2.en.srt', 'Ember 2.srt'], array_column($finder->find($second), 'relativePath'));
    }

    public function testNumberedSequelWithoutItsVideoIsNotClaimed(): void
    {
        $video = $this->media->file('Ember.mkv');
        $this->media->file('Ember The Return.srt');

        $this->assertSame([], (new ExternalSubtitleFinder())->find($video));
    }

    public function testSubsFolderOfASingleVideo(): void
    {
        $video = $this->media->file('Iron Meadow (2010)/Iron.Meadow.2010.mkv');
        $this->media->file('Iron Meadow (2010)/Subs/2_English.srt');
        $this->media->file('Iron Meadow (2010)/Subs/3_English (SDH).srt');
        $this->media->file('Iron Meadow (2010)/Subs/Arabic.srt');
        $this->media->file('Iron Meadow (2010)/Subs/Iron.Meadow.2010.de.forced.srt');
        $this->media->file('Iron Meadow (2010)/Subs/Some Other Film.en.srt');

        $this->assertSame([
            'Subs/2_English.srt'                    => ['srt', 'en', false, false],
            'Subs/3_English (SDH).srt'              => ['srt', 'en', false, true],
            'Subs/Arabic.srt'                       => ['srt', 'ar', false, false],
            'Subs/Iron.Meadow.2010.de.forced.srt'   => ['srt', 'de', true, false],
        ], $this->summarize((new ExternalSubtitleFinder())->find($video)));
    }

    public function testSubsFolderOfASeasonUsesEpisodeNames(): void
    {
        $video = $this->media->file('Season 1/Show.S01E01.mkv');
        $this->media->file('Season 1/Show.S01E02.mkv');
        $this->media->file('Season 1/subtitles/Show.S01E01.en.srt');
        $this->media->file('Season 1/subtitles/Show.S01E02.en.srt');
        $this->media->file('Season 1/subtitles/English.srt');
        $this->media->file('Season 1/subtitles/Show.S01E01/4_French.srt');
        $this->media->file('Season 1/subtitles/Show.S01E01/track.srt');
        $this->media->file('Season 1/subtitles/Show.S01E02/4_French.srt');

        $this->assertSame([
            'subtitles/Show.S01E01.en.srt'       => ['srt', 'en', false, false],
            'subtitles/Show.S01E01/4_French.srt' => ['srt', 'fr', false, false],
            'subtitles/Show.S01E01/track.srt'    => ['srt', null, false, false],
        ], $this->summarize((new ExternalSubtitleFinder())->find($video)));
    }

    public function testNonAsciiNames(): void
    {
        $video = $this->media->file('ليلة في المدينة (2016).mp4');
        $this->media->file('ليلة في المدينة (2016).ar.srt');

        $this->assertSame(
            ['ليلة في المدينة (2016).ar.srt' => ['srt', 'ar', false, false]],
            $this->summarize((new ExternalSubtitleFinder())->find($video)),
        );
    }

    public function testLinkOutOfTheFolderIsIgnored(): void
    {
        $video   = $this->media->file('movies/Film.mkv');
        $outside = $this->media->file('secret/Film.en.srt');

        if (! @symlink($outside, $this->media->path . '/movies/Film.en.srt')) {
            $this->markTestSkipped('Symbolic links are not available.');
        }

        $this->assertSame([], (new ExternalSubtitleFinder())->find($video));
    }

    public function testMissingFolderIsAnErrorRatherThanNoSubtitles(): void
    {
        $this->expectException(SubtitleDiscoveryException::class);

        (new ExternalSubtitleFinder())->find($this->media->path . '/unmounted/Film.mkv');
    }

    /**
     * @param list<ExternalSubtitle> $found
     *
     * @return array<string, array{string, string|null, bool, bool}>
     */
    private function summarize(array $found): array
    {
        $summary = [];

        foreach ($found as $subtitle) {
            $this->assertSame(! in_array($subtitle->format, [SubtitleFormat::VobSub, SubtitleFormat::Pgs], true), $subtitle->format->isText());
            $summary[$subtitle->relativePath] = [$subtitle->format->value, $subtitle->language, $subtitle->isForced, $subtitle->isSdh];
        }

        return $summary;
    }
}
