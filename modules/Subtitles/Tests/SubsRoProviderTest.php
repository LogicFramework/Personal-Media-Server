<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Http\HttpResponse;
use Modules\Subtitles\Providers\SubsRoProvider;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Providers\SubtitleQuery;
use Modules\Subtitles\Tests\Support\FakeHttp;
use Modules\Subtitles\Tests\Support\ZipBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Subs.ro's answers as fixtures built from its published API description; no network.
 *
 * @internal
 */
final class SubsRoProviderTest extends CIUnitTestCase
{
    private const SRT = "1\n00:00:01,000 --> 00:00:02,000\nBuna\n";

    public function testItAsksByTmdbNumberAndSendsTheKeyInAHeaderOnly(): void
    {
        $http = new FakeHttp($this->json());

        $this->provider($http)->search($this->episode());

        $this->assertSame('https://api.subs.ro/v1.0/search/tmdbid/4242?language=ro', $http->urls[0]);
        $this->assertSame('test-key', $http->headers[0]['X-Subs-Api-Key']);
        $this->assertStringNotContainsString('test-key', $http->urls[0]);
    }

    public function testItFallsBackToTheTitleAndMapsTheLanguage(): void
    {
        $http = new FakeHttp(new HttpResponse(200, '{"items":[]}'));

        $this->provider($http)->search(new SubtitleQuery('Amélie / Co', 2001, null, null, null, 'hu'));

        $this->assertSame('https://api.subs.ro/v1.0/search/title/Am%C3%A9lie%20%2F%20Co?language=ung', $http->urls[0]);
    }

    public function testALanguageItDoesNotListIsNotAsked(): void
    {
        $http = new FakeHttp();

        try {
            $this->provider($http)->search(new SubtitleQuery('Ember', null, null, null, 1, 'ja'));
            $this->fail('Expected a failure.');
        } catch (SubtitleProviderException $e) {
            $this->assertSame(SubtitleProviderException::UNSUPPORTED, $e->errorCode);
            $this->assertSame([], $http->urls);
        }
    }

    public function testAnEpisodeKeepsTheSeriesOfItsSeasonAndSeasonsNotNamed(): void
    {
        $found = $this->provider(new FakeHttp($this->json()))->search($this->episode());

        // Not season 1, not a movie, not English, not an id with a path, not a non-object.
        $this->assertSame([101, 103, 106], array_map(static fn (SubtitleCandidate $c): int => (int) $c->reference, $found));
        $this->assertSame(2, $found[0]->season);
        $this->assertSame(5, $found[0]->episode);
        $this->assertSame('ro', $found[0]->language);
        $this->assertTrue($found[1]->hearingImpaired);
        $this->assertSame(16, strlen($found[0]->id()));
    }

    public function testAMovieKeepsMoviesOnly(): void
    {
        $found = $this->provider(new FakeHttp($this->json()))->search(new SubtitleQuery('Ember', 2020, null, null, 4242, 'ro'));

        $this->assertSame([104], array_map(static fn (SubtitleCandidate $c): int => (int) $c->reference, $found));
        $this->assertNull($found[0]->season);
    }

    public function testTextFromTheInternetIsCleaned(): void
    {
        $body = json_encode(['items' => [['id' => 7, 'title' => "A\x00B\n" . str_repeat('x', 500), 'language' => 'ro', 'type' => 'movie']]], JSON_THROW_ON_ERROR);

        $found = $this->provider(new FakeHttp(new HttpResponse(200, $body)))->search(new SubtitleQuery('Ember', null, null, null, 1, 'ro'));

        $this->assertSame(200, mb_strlen($found[0]->release));
        $this->assertStringNotContainsString("\x00", $found[0]->release);
    }

    public function testAnUnknownTitleIsAnEmptyAnswer(): void
    {
        $this->assertSame([], $this->provider(new FakeHttp(new HttpResponse(404, '{"status":404}')))->search($this->episode()));
    }

    #[DataProvider('failures')]
    public function testFailuresHaveStableCodes(HttpResponse|HttpException $answer, string $code): void
    {
        try {
            $this->provider(new FakeHttp($answer))->search($this->episode());
            $this->fail('Expected a failure.');
        } catch (SubtitleProviderException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertStringNotContainsString('test-key', $e->getMessage());
            $this->assertStringNotContainsString('subs.ro', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{HttpResponse|HttpException, string}>
     */
    public static function failures(): iterable
    {
        yield 'bad key' => [new HttpResponse(401, '{"status":401}'), SubtitleProviderException::UNAUTHORIZED];
        yield 'limit' => [new HttpResponse(429, ''), SubtitleProviderException::RATE_LIMITED];
        yield 'server error' => [new HttpResponse(503, ''), SubtitleProviderException::UNAVAILABLE];
        yield 'unreachable' => [new HttpException(HttpException::UNREACHABLE, 'down'), SubtitleProviderException::UNAVAILABLE];
        yield 'too large' => [new HttpException(HttpException::TOO_LARGE, 'big'), SubtitleProviderException::INVALID];
        yield 'not json' => [new HttpResponse(200, '<html>'), SubtitleProviderException::INVALID];
    }

    public function testWithoutAKeyNothingIsAsked(): void
    {
        $http   = new FakeHttp();
        $config = new Subtitles();
        $config->subsroApiKey = '';

        $this->assertFalse((new SubsRoProvider($http, $config))->isConfigured());
        $this->expectException(SubtitleProviderException::class);

        (new SubsRoProvider($http, $config))->search($this->episode());
    }

    public function testAMovieDownloadIsTheSubtitleInsideTheArchive(): void
    {
        $zip  = (new ZipBuilder())->add('Ember.srt', self::SRT)->build();
        $http = new FakeHttp(new HttpResponse(200, $zip));

        $file = $this->provider($http)->download($this->candidate('104', null, null));

        $this->assertSame('Ember.srt', $file->name);
        $this->assertSame(self::SRT, $file->content);
        $this->assertSame('https://api.subs.ro/v1.0/subtitle/104/download', $http->urls[0]);
    }

    public function testASeasonPackGivesTheFileOfTheEpisode(): void
    {
        $zip = (new ZipBuilder())
            ->add('Ember.S02E04.srt', "1\n00:00:01,000 --> 00:00:02,000\nPatru\n")
            ->add('Ember.S02E05.srt', self::SRT)
            ->add('Ember.S02E15.srt', "1\n00:00:01,000 --> 00:00:02,000\nCincisprezece\n")
            ->build();

        $file = $this->provider(new FakeHttp(new HttpResponse(200, $zip)))->download($this->candidate('101', 2, 5));

        $this->assertSame('Ember.S02E05.srt', $file->name);
        $this->assertSame(self::SRT, $file->content);
    }

    public function testASeasonPackWithoutTheEpisodeGivesNothing(): void
    {
        $zip = (new ZipBuilder())->add('Ember.S02E04.srt', self::SRT)->add('Ember.S02E06.srt', self::SRT)->build();

        try {
            $this->provider(new FakeHttp(new HttpResponse(200, $zip)))->download($this->candidate('101', 2, 5));
            $this->fail('Expected a failure.');
        } catch (SubtitleProviderException $e) {
            $this->assertSame(SubtitleProviderException::NO_FILE, $e->errorCode);
        }
    }

    public function testAnArchiveOfOneFileIsTakenWhateverItIsCalled(): void
    {
        $zip = (new ZipBuilder())->add('subtitrare.srt', self::SRT)->build();

        $file = $this->provider(new FakeHttp(new HttpResponse(200, $zip)))->download($this->candidate('101', 2, 5));

        $this->assertSame('subtitrare.srt', $file->name);
    }

    public function testOnlyANumberIsEverDownloaded(): void
    {
        foreach (['../x', '1/download', '1?x=1', "12\n", '', 'https://evil.example/1', '1234567890123'] as $reference) {
            $http = new FakeHttp();

            try {
                $this->provider($http)->download($this->candidate($reference, null, null));
                $this->fail('Refused: ' . $reference);
            } catch (SubtitleProviderException $e) {
                $this->assertSame(SubtitleProviderException::INVALID, $e->errorCode);
                $this->assertSame([], $http->urls);
            }
        }
    }

    public function testEpisodeNumbersAreRecognizedInFileNames(): void
    {
        $this->assertTrue(SubsRoProvider::namesEpisode('Ember.S02E05.720p.srt', 2, 5));
        $this->assertTrue(SubsRoProvider::namesEpisode('ember s2 e5.srt', 2, 5));
        $this->assertTrue(SubsRoProvider::namesEpisode('Ember 2x05.srt', 2, 5));
        $this->assertFalse(SubsRoProvider::namesEpisode('Ember.S02E15.srt', 2, 5));
        $this->assertFalse(SubsRoProvider::namesEpisode('Ember.S12E05.srt', 2, 5));
        $this->assertFalse(SubsRoProvider::namesEpisode('Ember.S02E05E06.srt', 2, 6));
    }

    private function provider(FakeHttp $http): SubsRoProvider
    {
        $config               = new Subtitles();
        $config->subsroApiKey = 'test-key';

        return new SubsRoProvider($http, $config);
    }

    private function episode(): SubtitleQuery
    {
        return new SubtitleQuery('Ember', 2020, 2, 5, 4242, 'ro', 'Ember.S02E05.720p.WEB.x264-GRP.mkv');
    }

    private function candidate(string $reference, ?int $season, ?int $episode): SubtitleCandidate
    {
        return new SubtitleCandidate('subsro', $reference, 'ro', 'x', false, $season, $episode);
    }

    private function json(): HttpResponse
    {
        return new HttpResponse(200, (string) file_get_contents(__DIR__ . '/fixtures/subsro-series.json'));
    }
}
