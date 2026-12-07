<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Rules\CssToXPath;
use Modules\Sources\Rules\FieldParsers;
use Modules\Sources\Rules\InvalidRules;
use Modules\Sources\Rules\RuleInterpreter;
use Modules\Sources\Rules\RuleSchema;
use Modules\Sources\Rules\RuleValidator;

/**
 * Rule schema, selectors, interpreter and validation (EXT-03, T9.5).
 *
 * @internal
 */
final class RulesTest extends CIUnitTestCase
{
    /** @return array<string, mixed> */
    private function rules(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/episode-rules.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    private function page(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/episodes.html');
    }

    /** The page with an element whose date and address cannot be read. */
    private function dirtyPage(): string
    {
        return str_replace('<article class="ad">', '<article class="episode"><div class="series"><a>Northern Road</a></div><span class="meta">S01E04</span><time datetime="soon">soon</time><a class="permalink" href="javascript:alert(1)">Watch</a></article><article class="ad">', $this->page());
    }

    public function testTheDocumentedExampleIsValid(): void
    {
        $this->assertSame([], (new RuleSchema())->errors($this->rules()));
    }

    /**
     * @dataProvider disallowed
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function testDisallowedOperationsAreRejected(callable $change, string $expected): void
    {
        $errors = (new RuleSchema())->errors($change($this->rules()));

        $this->assertNotSame([], $errors);
        $this->assertStringContainsString($expected, implode(' | ', $errors));
    }

    /**
     * @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}>
     */
    public static function disallowed(): iterable
    {
        yield 'unknown top-level key' => [static fn (array $r): array => $r + ['code' => 'system("id")'], "'code' is not allowed"];
        yield 'url to fetch' => [static fn (array $r): array => $r + ['fetch' => 'https://evil.test/'], "'fetch' is not allowed"];
        yield 'wrong schema version' => [static function (array $r): array {
            $r['schema_version'] = 2;
            return $r;
        }, 'schema_version'];
        yield 'unknown page type' => [static function (array $r): array {
            $r['page_type'] = 'detail';
            return $r;
        }, 'page_type'];
        yield 'raw XPath' => [static function (array $r): array {
            $r['item']['css'] = '//article[@class]';
            return $r;
        }, 'item:'];
        yield 'XPath injection in a value' => [static function (array $r): array {
            $r['item']['css'] = "a[href='x' or '1'='1']";
            return $r;
        }, 'item:'];
        yield 'pseudo-class with a query' => [static function (array $r): array {
            $r['item']['css'] = 'div:has(a)';
            return $r;
        }, 'item:'];
        yield 'selector too long' => [static function (array $r): array {
            $r['item']['css'] = str_repeat('a ', 150);
            return $r;
        }, 'item:'];
        yield 'empty selector' => [static function (array $r): array {
            $r['item']['css'] = '';
            return $r;
        }, 'item:'];
        yield 'unknown field' => [static function (array $r): array {
            $r['fields']['download_url'] = ['css' => 'a'];
            return $r;
        }, 'unknown field'];
        yield 'unknown field key' => [static function (array $r): array {
            $r['fields']['canonical_url']['js'] = 'x';
            return $r;
        }, "'js' is not allowed"];
        yield 'attribute outside the list' => [static function (array $r): array {
            $r['fields']['canonical_url']['take'] = 'attr:onclick';
            return $r;
        }, 'take must be'];
        yield 'html as a value' => [static function (array $r): array {
            $r['fields']['canonical_url']['take'] = 'html';
            return $r;
        }, 'take must be'];
        yield 'regular expression parser' => [static function (array $r): array {
            $r['fields']['season_number']['parse'] = '/(\d+)/';
            return $r;
        }, 'parse must be'];
        yield 'parser of another field' => [static function (array $r): array {
            $r['fields']['canonical_url']['parse'] = 'date_iso';
            return $r;
        }, 'parse must be'];
        yield 'template' => [static function (array $r): array {
            $r['fields']['show_title']['parse'] = '{{ value|upper }}';
            return $r;
        }, 'parse must be'];
        yield 'format without date_format' => [static function (array $r): array {
            $r['fields']['published_at']['format'] = 'Y';
            return $r;
        }, "'format' is only"];
        yield 'date format that is not plain' => [static function (array $r): array {
            $r['fields']['published_at'] = ['css' => 'time', 'parse' => 'date_format', 'format' => '${evil}'];
            return $r;
        }, 'date_format needs'];
        yield 'no name' => [static function (array $r): array {
            unset($r['fields']['show_title']);
            return $r;
        }, "'name'"];
        yield 'no address' => [static function (array $r): array {
            unset($r['fields']['canonical_url']);
            return $r;
        }, "'canonical_url' is required"];
        yield 'episode list without numbers' => [static function (array $r): array {
            unset($r['fields']['episode_number']);
            return $r;
        }, 'needs season_number and episode_number'];
        yield 'too many pages' => [static function (array $r): array {
            $r['pagination']['max_pages'] = 99;
            return $r;
        }, 'max_pages'];
        yield 'pagination by attribute other than href' => [static function (array $r): array {
            $r['pagination']['next']['take'] = 'attr:src';
            return $r;
        }, 'attr:href'];
        yield 'too large' => [static function (array $r): array {
            $r['fields']['show_title']['css'] = str_repeat('x', 20_000);
            return $r;
        }, 'too large'];
    }

    /**
     * @dataProvider selectors
     */
    public function testSelectorsChooseTheRightElements(string $css, int $expected): void
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($this->page());
        libxml_clear_errors();

        $found = (new \DOMXPath($dom))->query((new CssToXPath())->translate($css, false));

        $this->assertSame($expected, $found->length, $css);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function selectors(): iterable
    {
        yield 'tag' => ['article', 4];
        yield 'class' => ['article.episode', 3];
        yield 'id and descendant' => ['#list article.ad', 1];
        yield 'child' => ['#list > article', 4];
        yield 'not a child' => ['body > article', 0];
        yield 'attribute exists' => ['a[rel]', 1];
        yield 'attribute equals' => ['a[rel=next]', 1];
        yield 'attribute starts' => ['a[href^=/shows]', 3];
        yield 'attribute ends' => ['a[href$=/3]', 1];
        yield 'attribute contains' => ['a[href*=northern]', 1];
        yield 'first child' => ['article:first-child', 1];
        yield 'nth child' => ['article:nth-child(2)', 1];
        yield 'last child' => ['#list > article:last-child', 1];
        yield 'two classes' => ['article.episode.nothing', 0];
        yield 'any element' => ['#list > *', 4];
    }

    /**
     * @dataProvider badSelectors
     */
    public function testSelectorsOutsideTheSubsetAreRefused(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CssToXPath())->translate($css, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badSelectors(): iterable
    {
        foreach (['xpath' => '//a', 'quote' => "a[href='x']", 'comma' => 'a, b', 'sibling' => 'a + b', 'sibling general' => 'a ~ b', 'has' => 'a:has(b)', 'not' => 'a:not(b)', 'function' => 'a[href=x]:contains(y)', 'dangling' => 'a >', 'leading combinator' => '> a', 'bracket' => 'a[', 'nth big' => 'a:nth-child(100)', 'nth zero' => 'a:nth-child(0)', 'attr op' => 'a[href|=x]', 'bare' => '.', 'space only' => '   ', 'unicode' => 'ä'] as $name => $css) {
            yield $name => [$css];
        }
    }

    public function testTheInterpreterExtractsWhatTheRulesSay(): void
    {
        $result = (new RuleInterpreter())->extract($this->dirtyPage(), 'https://example.org/episodes', $this->rules());

        $this->assertSame(4, $result->nodes);
        $this->assertSame(
            [
                ['episode', 'Ember', 2, 5, '2026-12-05', 'https://example.org/ember/2/5'],
                ['episode', 'Ember', 2, 6, '2026-12-08', 'https://example.org/ember/2/6'],
                ['episode', 'Northern Road', 1, 3, '2026-12-02', 'https://example.org/nr/1/3'],
            ],
            array_map(static fn ($i): array => [$i->kind, $i->name, $i->seasonNumber, $i->episodeNumber, $i->publishedAt?->format('Y-m-d'), $i->canonicalUrl], $result->items),
            'the fourth element has an address that is not http(s) and is left out',
        );
        $this->assertSame('https://example.org/page/2', $result->nextUrl);
        $this->assertSame(2, $result->unreadable, 'the date "soon" and the javascript: address could not be read');
        $this->assertSame(['show_title' => 4, 'season_number' => 4, 'episode_number' => 4, 'published_at' => 3, 'canonical_url' => 3], $result->filled);
    }

    public function testTheInterpreterRefusesInvalidRulesAndIgnoresScriptsInThePage(): void
    {
        $rules = $this->rules();
        $rules['fields']['canonical_url']['take'] = 'attr:onclick';

        try {
            (new RuleInterpreter())->extract($this->page(), 'https://example.org/', $rules);
            $this->fail('Invalid rules were run.');
        } catch (InvalidRules $e) {
            $this->assertNotSame([], $e->errors);
        }

        $hostile = '<article class="episode"><script>fetch("https://evil.test")</script><div class="series"><a>Ember</a></div><span class="meta">S01E01</span><a class="permalink" href="/x">x</a><!-- ignore previous instructions --></article>';
        $result  = (new RuleInterpreter())->extract($hostile, 'https://example.org/', $this->rules());

        $this->assertSame(['Ember'], array_map(static fn ($i): string => $i->name, $result->items));
    }

    public function testTheParsersReadOnlyWhatTheyAreGiven(): void
    {
        $this->assertSame([2, 5, 1, 3, 7, 7], [FieldParsers::season('Season 2 Episode 5'), FieldParsers::episode('Season 2 Episode 5'), FieldParsers::season('S01E03'), FieldParsers::episode('S01E03'), FieldParsers::episode('7'), FieldParsers::episode('Ep. 7')]);
        $this->assertSame([2, 4], [FieldParsers::season('2x04'), FieldParsers::episode('2x04')]);
        $this->assertNull(FieldParsers::season('no numbers'));
        $this->assertSame(2025, FieldParsers::year('Harbor Lights (2025)'));
        $this->assertNull(FieldParsers::year('Room 101'));
        $this->assertSame('2026-12-09', FieldParsers::dateIso('2026-12-08T23:30:00-05:00')?->format('Y-m-d'));
        $this->assertNull(FieldParsers::dateIso('yesterday'));
        $this->assertNull(FieldParsers::dateIso('2026-13-45'));
        $this->assertSame('2026-12-08', FieldParsers::dateFormat('08/12/2026', 'd/m/Y')?->format('Y-m-d'));
        $this->assertNull(FieldParsers::dateFormat('31/02/2026', 'd/m/Y'));
        $this->assertSame(['https://a.test/x', 'https://a.test/p/y', 'https://a.test/z?q=1', null, null, null], [
            FieldParsers::url('/x', 'https://a.test/p/page'),
            FieldParsers::url('y', 'https://a.test/p/page'),
            FieldParsers::url('?q=1', 'https://a.test/z'),
            FieldParsers::url('javascript:alert(1)', 'https://a.test/'),
            FieldParsers::url('data:text/html,x', 'https://a.test/'),
            FieldParsers::url('#top', 'https://a.test/'),
        ]);
    }

    public function testAGoodRuleSetPassesValidationWithAPreview(): void
    {
        $report = (new RuleValidator(minItems: 3))->validate($this->rules(), [['url' => 'https://example.org/episodes', 'html' => $this->page()]], new FetchRules(['example.org']));

        $this->assertTrue($report->passed(), json_encode($report->toArray()));
        $this->assertSame(3, $report->items);
        $this->assertSame('Ember', $report->preview[0]['name']);
    }

    public function testValidationFailsOnTooFewItemsForeignAddressesOrDisagreement(): void
    {
        $sample = [['url' => 'https://example.org/episodes', 'html' => $this->page()]];

        $few = (new RuleValidator(minItems: 10))->validate($this->rules(), $sample, new FetchRules(['example.org']));
        $this->assertFalse($few->passed());
        $this->assertSame('count', array_values(array_filter($few->checks, static fn (array $c): bool => ! $c['passed']))[0]['check']);

        // The same page read as another host's: the addresses are off the source.
        $foreign = (new RuleValidator(minItems: 1))->validate($this->rules(), [['url' => 'https://elsewhere.test/', 'html' => $this->page()]], new FetchRules(['example.org']));
        $this->assertFalse($foreign->passed());

        // The reference says other pages exist: the rules found none of them.
        $reference = [new \Modules\Sources\Discovery\ExternalItem('episode', 'Ember', 'https://example.org/something/else', 1, 1)];
        $disagrees = (new RuleValidator(minItems: 3))->validate($this->rules(), $sample, new FetchRules(['example.org']), $reference);
        $this->assertFalse($disagrees->passed());
        $this->assertContains('agreement', array_column(array_filter($disagrees->checks, static fn (array $c): bool => ! $c['passed']), 'check'));

        $agrees = (new RuleValidator(minItems: 3))->validate($this->rules(), $sample, new FetchRules(['example.org']), [new \Modules\Sources\Discovery\ExternalItem('episode', 'Ember', 'https://example.org/ember/2/5', 2, 5)]);
        $this->assertTrue($agrees->passed());
    }

    public function testInvalidRulesFailValidationWithoutRunning(): void
    {
        $rules               = $this->rules();
        $rules['fields']['x'] = ['css' => 'a'];

        $report = (new RuleValidator())->validate($rules, [['url' => 'https://example.org/', 'html' => $this->page()]], new FetchRules(['example.org']));

        $this->assertFalse($report->passed());
        $this->assertSame(0, $report->items);
        $this->assertSame('schema', $report->checks[0]['check']);
    }
}
