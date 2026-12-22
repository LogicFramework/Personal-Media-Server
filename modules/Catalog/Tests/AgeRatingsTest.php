<?php

declare(strict_types=1);

namespace Modules\Catalog\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Catalog\Services\AgeRatings;
use Modules\Catalog\Support\Scope;
use Modules\Library\Services\AgeLimit;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Content ratings read as minimum ages, per country (PRO-05), and the age limit as the catalog's
 * scope carries it.
 *
 * @internal
 */
final class AgeRatingsTest extends CIUnitTestCase
{
    /** @return iterable<string, array{string|null, string|null, int|null}> */
    public static function labels(): iterable
    {
        yield 'US film G' => ['G', 'US', 0];
        yield 'US film PG' => ['PG', 'US', 10];
        yield 'US film PG-13' => ['PG-13', 'US', 13];
        yield 'US film R' => ['R', 'US', 17];
        yield 'US film NC-17' => ['NC-17', 'US', 18];
        yield 'US television TV-Y' => ['TV-Y', 'US', 0];
        yield 'US television TV-Y7' => ['TV-Y7', 'US', 7];
        yield 'US television TV-PG' => ['TV-PG', 'US', 10];
        yield 'US television TV-14' => ['TV-14', 'US', 14];
        yield 'US television TV-MA' => ['TV-MA', 'US', 17];
        yield 'US not rated' => ['NR', 'US', null];
        yield 'GB U' => ['U', 'GB', 0];
        yield 'GB PG is not the US one' => ['PG', 'GB', 8];
        yield 'GB 12A' => ['12A', 'GB', 12];
        yield 'GB 15' => ['15', 'GB', 15];
        yield 'GB R18' => ['R18', 'GB', 18];
        yield 'DE plain' => ['16', 'DE', 16];
        yield 'DE with FSK' => ['FSK 12', 'DE', 12];
        yield 'FR everyone' => ['TP', 'FR', 0];
        yield 'FR television' => ['-10', 'FR', 10];
        yield 'RO everyone' => ['AG', 'RO', 0];
        yield 'RO parental under 12' => ['AP-12', 'RO', 12];
        yield 'RO 15' => ['N-15', 'RO', 15];
        yield 'RO 18' => ['IM-18', 'RO', 18];
        yield 'RO 18 XXX' => ['IM-18-XXX', 'RO', 18];
        yield 'RO television parental' => ['AP', 'RO', 12];
        yield 'case and spaces' => [' pg-13 ', 'us', 13];
        yield 'a number in a country without a table' => ['12', 'NL', 12];
        yield 'a plus sign' => ['18+', 'RO', 18];
        yield 'a word in a country without a table' => ['AL', 'NL', null];
        yield 'empty' => ['', 'US', null];
        yield 'none' => [null, 'US', null];
        yield 'no country' => ['PG-13', null, null];
    }

    #[DataProvider('labels')]
    public function testALabelIsReadWithTheTableOfItsCountry(?string $label, ?string $country, ?int $age): void
    {
        $this->assertSame($age, AgeRatings::age($label, $country));
    }

    public function testALabelOfUnknownCountryTakesTheFirstTableThatKnowsIt(): void
    {
        $this->assertSame(13, AgeRatings::guess('PG-13'));
        $this->assertSame(10, AgeRatings::guess('PG'));
        $this->assertSame(12, AgeRatings::guess('12A'));
        $this->assertSame(15, AgeRatings::guess('N-15'));
        $this->assertNull(AgeRatings::guess('Unrated'));
    }

    /** @return iterable<string, array{string|null, array{label: string, age: int|null}|null}> */
    public static function written(): iterable
    {
        yield 'a plain label' => ['PG-13', ['label' => 'PG-13', 'age' => 13]];
        yield 'as Kodi writes it' => ['Rated PG-13', ['label' => 'PG-13', 'age' => 13]];
        yield 'with the reason' => ['Rated R for violence and language', ['label' => 'R', 'age' => 17]];
        yield 'a country and a colon' => ['GB:PG', ['label' => 'PG', 'age' => 8]];
        yield 'a country and a hyphen' => ['DE-16', ['label' => '16', 'age' => 16]];
        yield 'a hyphen of the label' => ['AP-12', ['label' => 'AP-12', 'age' => 12]];
        yield 'television' => ['TV-MA', ['label' => 'TV-MA', 'age' => 17]];
        yield 'a list' => ['US:Rated PG-13 / DE:FSK 12', ['label' => 'PG-13', 'age' => 13]];
        yield 'the first of a known age' => ['AU:M / US:R', ['label' => 'R', 'age' => 17]];
        yield 'a label of a country without a table' => ['AU:M', ['label' => 'M', 'age' => null]];
        yield 'not rated' => ['Not Rated', ['label' => 'Not Rated', 'age' => null]];
        yield 'not applicable' => ['N/A', null];
        yield 'nothing' => [' / ', null];
        yield 'none' => [null, null];
    }

    /** @param array{label: string, age: int|null}|null $rating */
    #[DataProvider('written')]
    public function testARatingIsReadAsNfoFilesWriteIt(?string $text, ?array $rating): void
    {
        $this->assertSame($rating, AgeRatings::written($text));
    }

    public function testALabelIsStoredTrimmedAndShort(): void
    {
        $this->assertSame('PG-13', AgeRatings::label("  PG-13\n"));
        $this->assertNull(AgeRatings::label('   '));
        $this->assertSame(AgeRatings::MAX_LABEL, mb_strlen((string) AgeRatings::label(str_repeat('x', 50))));
    }

    public function testTheScopeCarriesTheAgeLimitWithoutTakingItForATitle(): void
    {
        $scope = [3, Scope::title(42), Scope::ageLimit(new AgeLimit(12, false))];

        $this->assertSame([3], Scope::libraries($scope));
        $this->assertSame([42], Scope::titles($scope));
        $this->assertEquals(new AgeLimit(12, false), Scope::limitOf($scope));
        $this->assertNull(Scope::limitOf([3, Scope::title(42)]));

        foreach (AgeRatings::LIMITS as $age) {
            foreach ([true, false] as $unrated) {
                $this->assertEquals(new AgeLimit($age, $unrated), Scope::limitOf([Scope::ageLimit(new AgeLimit($age, $unrated))]));
            }
        }

        $binds = [];
        $this->assertStringContainsString('rating_age', Scope::condition('t', $scope, $binds));
        $this->assertSame([[3], [42], 12, 0], $binds);
    }

    public function testALimitAllowsUpToItsAgeAndUnratedOnlyIfSaid(): void
    {
        $limit = new AgeLimit(12, false);

        $this->assertTrue($limit->allows(0));
        $this->assertTrue($limit->allows(12));
        $this->assertFalse($limit->allows(13));
        $this->assertFalse($limit->allows(null));
        $this->assertTrue((new AgeLimit(12, true))->allows(null));
    }
}
