<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Discovery\AdapterRegistry;
use Modules\Sources\Discovery\DiscoveryChain;
use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Discovery\ItemValidator;
use Modules\Sources\Discovery\OfficialApiAdapter;
use Modules\Sources\Discovery\SourceEndpoint;
use Modules\Sources\Discovery\TitleParser;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Tests\Support\FakeNetwork;

/**
 * The discovery chain and its adapters on saved pages (EXT-02, T9.4).
 *
 * @internal
 */
final class DiscoveryTest extends CIUnitTestCase
{
    private const WP = 'example.org/wp-json/wp/v2/posts?per_page=50&orderby=date&order=desc&_fields=id,date_gmt,link,title';

    private FakeNetwork $net;
    private int $now = 1_800_000_000;
    private FetchRules $rules;
    private SourceEndpoint $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->net    = new FakeNetwork();
        $this->rules  = new FetchRules(['example.org'], minDelaySeconds: 5, dailyCap: 200);
        $this->source = new SourceEndpoint('https://example.org/', $this->rules);

        $this->net->names['example.org'] = ['93.184.216.34'];
        $this->net->page('example.org/robots.txt', '', ['content-type' => 'text/plain']);
    }

    private function fetcher(): Fetcher
    {
        return new Fetcher(
            new UrlPolicy(),
            $this->net,
            new AddressGuard(),
            $this->net,
            new MemoryHostLedger(),
            'PersonalMediaServer',
            static fn (): bool => true,
            fn (): int => $this->now,
            function (int $seconds): void {
                $this->now += $seconds;
            },
        );
    }

    private function discover(?SourceEndpoint $source = null, ?string $pinned = null, ?AdapterRegistry $adapters = null): \Modules\Sources\Discovery\DiscoveryResult
    {
        return (new DiscoveryChain($adapters ?? new AdapterRegistry()))->discover($this->fetcher(), $source ?? $this->source, $pinned);
    }

    private function wordpress(): void
    {
        $this->net->page(self::WP, (string) file_get_contents(__DIR__ . '/fixtures/wp-posts.json'), ['content-type' => 'application/json; charset=UTF-8']);
    }

    private function front(string $html): void
    {
        $this->net->page('example.org/', $html, ['content-type' => 'text/html']);
    }

    public function testWordPressPostsBecomeEpisodesAndMovies(): void
    {
        $this->wordpress();

        $result = $this->discover();

        $this->assertSame('wordpress', $result->method);
        $this->assertSame(
            [
                ['episode', 'Ember', 2, 5, 'https://example.org/ember-s02e05/', '2026-12-05'],
                ['movie', 'Harbor Lights (2025)', null, null, 'https://example.org/harbor-lights/', '2026-12-04'],
                ['episode', 'Northern Road', 1, 3, 'https://example.org/nr-1x03/', '2026-12-03'],
            ],
            array_map(static fn (ExternalItem $i): array => [$i->kind, $i->name, $i->seasonNumber, $i->episodeNumber, $i->canonicalUrl, $i->publishedAt?->format('Y-m-d')], $result->items),
        );
    }

    public function testAListedShowPageGivesItsEpisodeLinksAndNothingElse(): void
    {
        $this->net->page('example.org/seriale/dragoste-de-tata/', '<html><body><a href="/dragoste-de-tata-episodul-62/">Ep 62</a>'
            . '<a href="https://example.org/dragoste-de-tata-episodul-61/#comments">Ep 61</a><a href="/dragoste-de-tata-episodul-62/">again</a>'
            . '<a href="https://other.example/x-episodul-1/">elsewhere</a><a href="/despre-noi/">About</a></body></html>', ['content-type' => 'text/html']);
        $source = new SourceEndpoint('https://example.org/', $this->rules, rulePages: ['episode_list' => ['https://example.org/seriale/dragoste-de-tata/']]);

        $result = $this->discover($source);

        $this->assertSame('structured', $result->method);
        $this->assertSame(
            [['Dragoste De Tata', 1, 62], ['Dragoste De Tata', 1, 61]],
            array_map(static fn (ExternalItem $i): array => [$i->name, $i->seasonNumber, $i->episodeNumber], $result->items),
        );
        // Neither WordPress nor the front page was asked: only the listed page.
        $this->assertSame(['https://example.org/robots.txt', 'https://example.org/seriale/dragoste-de-tata/'], $this->net->urls());
    }

    public function testTheShowTitleIsTheHeadingOrTheTitleWithoutTheSiteName(): void
    {
        $title = static fn (string $html): ?string => \Modules\Sources\Discovery\PageLinksAdapter::title($html);

        $this->assertSame('Anne Yarisi – Cealaltă Mamă', $title('<html><head><title>X | Site</title></head><body><h1> Anne Yarisi &#8211; <b>Cealaltă</b> Mamă </h1></body></html>'));
        $this->assertSame('Kuruluş Osman', $title('<html><head><title>Kuruluş Osman - Seriale Turcești Online</title></head></html>'));
        $this->assertNull($title('<html><body>nothing</body></html>'));
    }

    public function testOnlyEpisodeAddressesAreRead(): void
    {
        $this->assertNull(\Modules\Sources\Discovery\PageLinksAdapter::fromAddress('https://example.org/contact/'));
        $this->assertNull(\Modules\Sources\Discovery\PageLinksAdapter::fromAddress('https://example.org/'));
        $this->assertSame(['name' => 'Kurulus Osman', 'season' => 5, 'episode' => 150], \Modules\Sources\Discovery\PageLinksAdapter::fromAddress('https://example.org/kurulus-osman-s05e150-subtitrat/'));
        $this->assertSame(['name' => 'Mireasa Din Istanbul', 'season' => 2, 'episode' => 7], \Modules\Sources\Discovery\PageLinksAdapter::fromAddress('https://example.org/mireasa-din-istanbul-sezonul-2-episodul-7/'));
    }

    public function testTheChainStopsAtTheFirstMethodThatYieldsItems(): void
    {
        $this->wordpress();
        $this->front('<html><head><link rel="alternate" type="application/rss+xml" href="/feed.xml"></head></html>');
        $this->net->page('example.org/feed.xml', (string) file_get_contents(__DIR__ . '/fixtures/feed.rss'), ['content-type' => 'application/rss+xml']);

        $this->discover();

        $this->assertSame(['https://example.org/robots.txt', 'https://example.org/wp-json/wp/v2/posts?per_page=50&orderby=date&order=desc&_fields=id,date_gmt,link,title'], $this->net->urls());
    }

    public function testWithoutWordPressItFallsBackToTheFeedTheFrontPageAnnounces(): void
    {
        $this->front('<html><head><link rel="alternate" type="application/rss+xml" href="/feed.xml"><link rel="alternate" type="text/html" href="/x"></head></html>');
        $this->net->page('example.org/feed.xml', (string) file_get_contents(__DIR__ . '/fixtures/feed.rss'), ['content-type' => 'application/rss+xml']);

        $result = $this->discover();

        $this->assertSame('feed', $result->method);
        $this->assertSame(
            [
                ['episode', 'Ember', 2, 6, '2026-12-08', 'https://example.org/media/ember-s02e06.mp4'],
                ['movie', 'Harbor Lights', null, null, '2026-12-07', null],
            ],
            array_map(static fn (ExternalItem $i): array => [$i->kind, $i->name, $i->seasonNumber, $i->episodeNumber, $i->publishedAt?->format('Y-m-d'), $i->enclosureUrl], $result->items),
            'the item whose address is on another host is dropped, and so is its enclosure when foreign',
        );
    }

    public function testAConfiguredAtomFeedIsRead(): void
    {
        $this->net->page('example.org/atom', (string) file_get_contents(__DIR__ . '/fixtures/feed.atom'), ['content-type' => 'application/atom+xml']);

        $result = $this->discover(new SourceEndpoint('https://example.org/', $this->rules, ['https://example.org/atom']));

        $this->assertSame('feed', $result->method);
        $this->assertSame([['Ember', 1, 1, 'https://example.org/ember-1-1']], array_map(static fn (ExternalItem $i): array => [$i->name, $i->seasonNumber, $i->episodeNumber, $i->canonicalUrl], $result->items));
        $this->assertSame('2026-11-30', $result->items[0]->publishedAt?->format('Y-m-d'));
    }

    public function testFeedsWithEntitiesOrNotXmlAreRefused(): void
    {
        $evil = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x; S01E01</title><link>https://example.org/a</link></item></channel></rss>';
        $this->net->page('example.org/evil', $evil, ['content-type' => 'application/rss+xml']);
        $this->net->page('example.org/junk', 'this is not xml <<<', ['content-type' => 'application/rss+xml']);

        $result = $this->discover(new SourceEndpoint('https://example.org/', $this->rules, ['https://example.org/evil', 'https://example.org/junk']));

        $this->assertFalse($result->found());
    }

    public function testJsonLdOnTheFrontPageIsTheLastMethod(): void
    {
        $this->front((string) file_get_contents(__DIR__ . '/fixtures/front-jsonld.html'));

        $result = $this->discover();

        $this->assertSame('structured', $result->method);
        $this->assertEqualsCanonicalizing(
            [
                ['movie', 'Harbor Lights', null, null],
                ['show', 'Northern Road', null, null],
                ['episode', 'Northern Road', 1, 4],
            ],
            array_map(static fn (ExternalItem $i): array => [$i->kind, $i->name, $i->seasonNumber, $i->episodeNumber], $result->items),
        );
    }

    public function testNothingFoundIsNotAnError(): void
    {
        $this->front('<html><body>Hello</body></html>');

        $result = $this->discover();

        $this->assertFalse($result->found());
        $this->assertSame([], $result->items);
    }

    public function testAPinnedMethodIsTriedFirst(): void
    {
        $this->wordpress();
        $this->front((string) file_get_contents(__DIR__ . '/fixtures/front-jsonld.html'));

        $this->assertSame('structured', $this->discover(null, 'structured')->method);
        $this->assertSame('wordpress', $this->discover(null, 'wordpress')->method);
    }

    public function testAnOfficialApiAdapterComesFirstWhenTheAdministratorChoseIt(): void
    {
        $this->wordpress();
        $api = new class () implements OfficialApiAdapter {
            public function name(): string
            {
                return 'example-api';
            }

            public function method(): string
            {
                return 'api';
            }

            public function discover(Fetcher $fetcher, SourceEndpoint $source): array
            {
                return [new ExternalItem(ExternalItem::MOVIE, 'From the API', 'https://example.org/api/1')];
            }
        };
        $registry = new AdapterRegistry([$api]);

        $this->assertSame('api', $this->discover(new SourceEndpoint('https://example.org/', $this->rules, [], 'example-api'), null, $registry)->method);
        $this->assertSame('wordpress', $this->discover(new SourceEndpoint('https://example.org/', $this->rules, [], null), null, $registry)->method, 'an adapter nobody chose is not used');
        $this->assertSame('wordpress', $this->discover(new SourceEndpoint('https://example.org/', $this->rules, [], 'unknown-api'), null, $registry)->method);
    }

    public function testWhatStopsTheFetcherStopsTheChain(): void
    {
        $this->net->page(self::WP, 'forbidden', ['content-type' => 'text/html'], 403);
        $this->front((string) file_get_contents(__DIR__ . '/fixtures/front-jsonld.html'));

        try {
            $this->discover();
            $this->fail('The chain went on after a block.');
        } catch (FetchException $e) {
            $this->assertSame(FetchException::BLOCKED, $e->reason);
        }

        $this->assertNotContains('https://example.org/', $this->net->urls(), 'no other method is tried on a blocked host');
    }

    public function testRobotsRulesMakeAMethodInapplicable(): void
    {
        $this->net->page('example.org/robots.txt', "User-agent: *\nDisallow: /wp-json\n", ['content-type' => 'text/plain']);
        $this->wordpress();
        $this->front((string) file_get_contents(__DIR__ . '/fixtures/front-jsonld.html'));

        $this->assertSame('structured', $this->discover()->method);
        $this->assertNotContains('https://example.org/wp-json/wp/v2/posts?per_page=50&orderby=date&order=desc&_fields=id,date_gmt,link,title', $this->net->urls());
    }

    public function testTheValidatorDropsWhatIsImplausible(): void
    {
        $rules = new FetchRules(['example.org']);
        $items = [
            new ExternalItem(ExternalItem::MOVIE, "  Harbor\x00 \u{202E}Lights  ", 'https://example.org/a'),
            new ExternalItem(ExternalItem::MOVIE, 'Harbor Lights', 'https://example.org/a'),
            new ExternalItem(ExternalItem::MOVIE, '', 'https://example.org/b'),
            new ExternalItem(ExternalItem::MOVIE, str_repeat('x', 301), 'https://example.org/c'),
            new ExternalItem(ExternalItem::MOVIE, 'Elsewhere', 'https://evil.test/d'),
            new ExternalItem(ExternalItem::MOVIE, 'Local', 'http://127.0.0.1/e'),
            new ExternalItem(ExternalItem::MOVIE, 'Script', 'javascript:alert(1)'),
            new ExternalItem(ExternalItem::EPISODE, 'No numbers', 'https://example.org/f'),
            new ExternalItem(ExternalItem::EPISODE, 'Too many', 'https://example.org/g', 900, 1),
            new ExternalItem(ExternalItem::EPISODE, 'Fine', 'https://example.org/h', 1, 2, new \DateTimeImmutable('+30 days'), 'https://evil.test/file.mp4'),
        ];

        $valid = (new ItemValidator())->valid($items, $rules);

        $this->assertSame(['Harbor Lights', 'Fine'], array_map(static fn (ExternalItem $i): string => $i->name, $valid));
        $this->assertNull($valid[1]->publishedAt, 'a date far in the future is not believed');
        $this->assertNull($valid[1]->enclosureUrl, 'an enclosure on a foreign host is dropped');
    }

    /**
     * @dataProvider titles
     *
     * @param array{kind: string, name: string, season: ?int, episode: ?int} $expected
     */
    public function testTitlesAreReadForSeasonsAndEpisodes(string $title, array $expected): void
    {
        $this->assertSame($expected, TitleParser::parse($title));
    }

    /**
     * @return iterable<string, array{string, array{kind: string, name: string, season: ?int, episode: ?int}}>
     */
    public static function titles(): iterable
    {
        yield 'SxxExx' => ['Ember S02E05 720p', ['kind' => 'episode', 'name' => 'Ember', 'season' => 2, 'episode' => 5]];
        yield 'dots' => ['Northern.Road.s01e12', ['kind' => 'episode', 'name' => 'Northern.Road', 'season' => 1, 'episode' => 12]];
        yield '1x03' => ['Northern Road - 1x03', ['kind' => 'episode', 'name' => 'Northern Road', 'season' => 1, 'episode' => 3]];
        yield 'words' => ['Ember Season 3, Episode 7', ['kind' => 'episode', 'name' => 'Ember', 'season' => 3, 'episode' => 7]];
        yield 'entities and tags' => ['<b>Ember</b> &amp; Co S01E01', ['kind' => 'episode', 'name' => 'Ember & Co', 'season' => 1, 'episode' => 1]];
        yield 'movie' => ['Harbor Lights (2025)', ['kind' => 'movie', 'name' => 'Harbor Lights (2025)', 'season' => null, 'episode' => null]];
    }
}
