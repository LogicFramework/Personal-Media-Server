<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests\Rules;

use Modules\Discovery\Config\Discovery;
use Modules\Discovery\Services\Rules\PersonCredit;
use Modules\Discovery\Services\Rules\Signal;
use Modules\Discovery\Services\Rules\TasteBuilder;
use PHPUnit\Framework\TestCase;

/**
 * How much what a profile did counts, and what it says about people and genres
 * (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §8).
 *
 * @internal
 */
final class TasteBuilderTest extends TestCase
{
    private function builder(): TasteBuilder
    {
        return new TasteBuilder(new Discovery());
    }

    public function testWeightHalvesInAYear(): void
    {
        $builder = $this->builder();

        $this->assertEqualsWithDelta(0.5, $builder->signalWeight('movie', 365), 1e-9);
        $this->assertEqualsWithDelta(1.5, $builder->signalWeight('movie', 0, playCount: 2), 1e-9);
        $this->assertEqualsWithDelta(0.4, $builder->signalWeight('show', 0, watchedEpisodes: 2), 1e-9);
        $this->assertEqualsWithDelta(1.0, $builder->signalWeight('show', 0, watchedEpisodes: 9), 1e-9);
        $this->assertEqualsWithDelta(3.0, $builder->signalWeight('like', 0), 1e-9);
        $this->assertEqualsWithDelta(-1.5, $builder->signalWeight('dislike', 365), 1e-9);
    }

    public function testABillingPositionAndEpisodesCountAsTheSpecSays(): void
    {
        $builder = $this->builder();

        $this->assertSame(1.0, $builder->creditWeight(new PersonCredit(1, 'actor', 2, null)));
        $this->assertSame(0.6, $builder->creditWeight(new PersonCredit(1, 'actor', 7, null)));
        $this->assertSame(0.3, $builder->creditWeight(new PersonCredit(1, 'actor', 25, null)));
        $this->assertSame(0.0, $builder->creditWeight(new PersonCredit(1, 'actor', 40, null)));
        $this->assertSame(1.0, $builder->creditWeight(new PersonCredit(1, 'actor', null, 12)));
        $this->assertSame(0.6, $builder->creditWeight(new PersonCredit(1, 'actor', null, 5)));
        $this->assertSame(0.3, $builder->creditWeight(new PersonCredit(1, 'actor', null, 1)));
        $this->assertSame(1.0, $builder->creditWeight(new PersonCredit(1, 'director', null, null)));
        $this->assertSame(0.5, $builder->creditWeight(new PersonCredit(1, 'writer', null, null)));
    }

    public function testPeopleCountByWhatTheyDidInTitlesOfTheProfile(): void
    {
        $signals = [
            new Signal('movie', 10, 1.0, [28], [new PersonCredit(1, 'actor', 0, null), new PersonCredit(2, 'actor', 5, null)], []),
            new Signal('movie', 11, 3.0, [28], [new PersonCredit(1, 'actor', 0, null)], []),
        ];

        $taste = $this->builder()->build($signals, [2 => 'like'], 10, [28 => 5]);

        $this->assertEqualsWithDelta(4.0, $taste->people[1], 1e-9);
        $this->assertEqualsWithDelta(0.6 + 3.0, $taste->people[2], 1e-9);
        $this->assertSame([1, 2], $taste->topPeople());
    }

    public function testTopPeopleAreTheFortyHighest(): void
    {
        $credits = [];

        for ($person = 1; $person <= 50; $person++) {
            $credits[] = new PersonCredit($person, 'actor', 0, null);
        }

        // Person n appears in n titles; person 99 is disliked and appears in none.
        $signals = [];

        for ($title = 1; $title <= 50; $title++) {
            $signals[] = new Signal('movie', $title, 1.0, [], array_slice($credits, $title - 1), []);
        }

        $taste = $this->builder()->build($signals, [99 => 'dislike'], 0, []);

        $this->assertSame(range(50, 11), $taste->topPeople());
        $this->assertEqualsWithDelta(-3.0, $taste->people[99], 1e-9);
    }

    public function testACommonGenreSaysLessThanARareOne(): void
    {
        $signals = [new Signal('movie', 10, 1.0, [18, 99], [], [])];

        $taste = $this->builder()->build($signals, [], 100, [18 => 80, 99 => 2]);

        $this->assertGreaterThan($taste->genres[18], $taste->genres[99]);
        $this->assertEqualsWithDelta(log(1 + 100 / 80), $taste->genres[18], 1e-9);
        $this->assertEqualsWithDelta(log(1 + 100 / 2), $taste->genreIdf[99], 1e-9);
    }
}
