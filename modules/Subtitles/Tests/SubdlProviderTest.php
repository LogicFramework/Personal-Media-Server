<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Modules\Subtitles\Config\Subtitles;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Http\HttpResponse;
use Modules\Subtitles\Providers\SubdlProvider;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Providers\SubtitleQuery;
use Modules\Subtitles\Tests\Support\FakeHttp;
use Modules\Subtitles\Tests\Support\ZipBuilder;

/**
 * SubDL's answers as fixtures; no network.
 *
 * @internal
 */
final class SubdlProviderTest extends CIUnitTestCase
{
    private const SRT = "1\n00:00:01,000 --> 00:00:02,000\nBuna\n";

    public function testItAsksForAnEpisodeByItsTmdbNumber(): void
    {
        $http = new FakeHttp($this->json('subdl-episode.json'));

        $this->provider($http)->search($this->episode());

        parse_str((string) parse_url($http->urls[0], PHP_URL_QUERY), $query);
        $this->assertSame('api.subdl.com', parse_url($http->urls[0], PHP_URL_HOST));
        $this->assertSame(
            ['api_key' => 'test-key', 'languages' => 'RO', 'type' => 'tv', 'subs_per_page' => '30', 'tmdb_id' => '4242', 'season_number' => '2', 'episode_number' => '5', 'full_season' => '0'],
            $query,
        );
    }

    public function testItAsksForAMovieByNameAndYearWhenThereIsNoTmdbNumber(): void
    {
        $http = new FakeHttp($this->json('subdl-episode.json'));

        $this->provider($http)->search(new SubtitleQuery('Amélie & Co', 2001, null, null, null, 'pt-BR'));

        parse_str((string) parse_url($http->urls[0], PHP_URL_QUERY), $query);
        $this->assertEquals(['type' => 'movie', 'film_name' => 'Amélie & Co', 'year' => '2001', 'languages' => 'BR_PT'], array_intersect_key($query, array_flip(['type', 'film_name', 'year', 'languages'])));
    }

    public function testResultsAreFilteredRankedAndBounded(): void
    {
        $found = $this->provider(new FakeHttp($this->json('subdl-episode.json')))->search($this->episode());

        // Not the season pack, another episode, another language, another host, a path with "..", a non-object.
        $this->assertSame(
            ['Ember.S02E05.720p.WEB.x264-GRP', 'Ember.S02E05.1080p.BluRay'],
            array_map(static fn (SubtitleCandidate $c): string => $c->release, $found),
        );
        // The release that shares the most words with the file is first; the hearing impaired one comes after.
        $this->assertTrue($found[1]->hearingImpaired);
        $this->assertSame('/subtitle/3197651-3213944.zip', $found[0]->reference);
        $this->assertSame('ro', $found[0]->language);
        $this->assertSame(16, strlen($found[0]->id()));
    }

    public function testTextFromTheInternetIsCleaned(): void
    {
        $body = json_encode(['status' => true, 'subtitles' => [['release_name' => "A\x00B\n" . str_repeat('x', 500), 'url' => '/subtitle/1-2.zip', 'lang' => 'RO']]], JSON_THROW_ON_ERROR);

        $found = $this->provider(new FakeHttp(new HttpResponse(200, $body)))->search($this->episode());

        $this->assertSame(200, mb_strlen($found[0]->release));
        $this->assertStringNotContainsString("\x00", $found[0]->release);
    }

    public function testAnUnknownTitleIsAnEmptyAnswer(): void
    {
        $found = $this->provider(new FakeHttp(new HttpResponse(200, '{"status":false,"error":"couldn\'t find movie or tv"}')))->search($this->episode());

        $this->assertSame([], $found);
    }

    #[DataProvider('failures')]
    public function testFailuresHaveStableCodes(HttpResponse|HttpException $answer, string $code): void
    {
        try {
            $this->provider(new FakeHttp($answer))->search($this->episode());
        } catch (SubtitleProviderException $e) {
            $this->assertSame($code, $e->errorCode);
            // Nothing in a message may leak the key or the address.
            $this->assertStringNotContainsString('test-key', $e->getMessage());
            $this->assertStringNotContainsString('subdl.com', $e->getMessage());

            return;
        }

        $this->fail('Expected a failure.');
    }

    /**
     * @return iterable<string, array{HttpResponse|HttpException, string}>
     */
    public static function failures(): iterable
    {
        yield 'bad key' => [new HttpResponse(403, '{"status":false,"error":"Invalid API key"}'), SubtitleProviderException::UNAUTHORIZED];
        yield 'bad key in a 200' => [new HttpResponse(200, '{"status":false,"error":"api_key is invalid"}'), SubtitleProviderException::UNAUTHORIZED];
        yield 'limit' => [new HttpResponse(429, ''), SubtitleProviderException::RATE_LIMITED];
        yield 'limit in a 200' => [new HttpResponse(200, '{"status":false,"error":"daily limit reached"}'), SubtitleProviderException::RATE_LIMITED];
        yield 'server error' => [new HttpResponse(503, ''), SubtitleProviderException::UNAVAILABLE];
        yield 'unreachable' => [new HttpException(HttpException::UNREACHABLE, 'down'), SubtitleProviderException::UNAVAILABLE];
        yield 'too large' => [new HttpException(HttpException::TOO_LARGE, 'big'), SubtitleProviderException::INVALID];
        yield 'not json' => [new HttpResponse(200, '<html>'), SubtitleProviderException::INVALID];
    }

    public function testWithoutAKeyNothingIsAsked(): void
    {
        $http   = new FakeHttp();
        $config = new Subtitles();
        $config->subdlApiKey = '';

        $this->assertFalse((new SubdlProvider($http, $config))->isConfigured());
        $this->expectException(SubtitleProviderException::class);

        (new SubdlProvider($http, $config))->search($this->episode());
    }

    public function testADownloadIsTheSubtitleInsideTheArchiveAndSendsNoKey(): void
    {
        $zip  = (new ZipBuilder())->add('Ember.S02E05.srt', self::SRT)->build();
        $http = new FakeHttp(new HttpResponse(200, $zip));

        $file = $this->provider($http)->download($this->candidate('/subtitle/3197651-3213944.zip'));

        $this->assertSame('Ember.S02E05.srt', $file->name);
        $this->assertSame(self::SRT, $file->content);
        $this->assertSame('https://dl.subdl.com/subtitle/3197651-3213944.zip', $http->urls[0]);
    }

    public function testOnlyAKnownKindOfPathIsEverDownloaded(): void
    {
        foreach (['https://evil.example/a.zip', '/subtitle/../x.zip', '/other/1-2.zip', '/subtitle/1-2.zip?x=1', "/subtitle/1-2.zip\n", ''] as $reference) {
            $http = new FakeHttp();

            try {
                $this->provider($http)->download($this->candidate($reference));
                $this->fail('Refused: ' . $reference);
            } catch (SubtitleProviderException $e) {
                $this->assertSame(SubtitleProviderException::INVALID, $e->errorCode);
                $this->assertSame([], $http->urls);
            }
        }
    }

    private function provider(FakeHttp $http): SubdlProvider
    {
        $config              = new Subtitles();
        $config->subdlApiKey = 'test-key';

        return new SubdlProvider($http, $config);
    }

    private function episode(): SubtitleQuery
    {
        return new SubtitleQuery('Ember', 2020, 2, 5, 4242, 'ro', 'Ember.S02E05.720p.WEB.x264-GRP.mkv');
    }

    private function candidate(string $reference): SubtitleCandidate
    {
        return new SubtitleCandidate('subdl', $reference, 'ro', 'x', false);
    }

    private function json(string $fixture): HttpResponse
    {
        return new HttpResponse(200, (string) file_get_contents(__DIR__ . '/fixtures/' . $fixture));
    }
}
