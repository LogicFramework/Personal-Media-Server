<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Metadata\Tests\Support\CorrectionTestCase;

/**
 * The content rating as TMDB gives it, and as an administrator corrects it on the correction
 * page: a rating set by hand is kept through refreshes like other corrected fields (PRO-05,
 * REC-07).
 *
 * @internal
 */
final class RatingCorrectionTest extends CorrectionTestCase
{
    private int $title = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->film('Star Wars (1977).mkv');
        // The fixture is rated PG in the United States and 12 in Germany.
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->films();
        $this->title = (int) $this->movie('Star Wars')['id'];
        $this->signIn($this->admin);
    }

    public function testTheRatingOfTheConfiguredCountryIsStoredWithItsAge(): void
    {
        $this->assertSame(['PG', 10], $this->rating());
        $this->visit("titles/{$this->title}")->assertSee('<span class="pms-rating ms-1"', null);
    }

    public function testARatingSetByHandIsKeptThroughRefreshes(): void
    {
        $this->submit("admin/titles/{$this->title}/rating", ['content_rating' => ' R ', 'rating_age' => ''])->assertRedirect();

        // The age comes from the label when none is given.
        $this->assertSame(['R', 17], $this->rating());

        $this->refresh();

        $this->assertSame(['R', 17], $this->rating());
        $this->visit("admin/titles/{$this->title}/match")->assertSee('Use the rating from TMDB again');

        $this->submit("admin/titles/{$this->title}/rating", ['content_rating' => 'Family', 'rating_age' => '6']);
        $this->refresh();

        $this->assertSame(['Family', 6], $this->rating());
    }

    public function testATitleCanBeMadeUnratedOnPurpose(): void
    {
        $this->submit("admin/titles/{$this->title}/rating", ['content_rating' => '', 'rating_age' => '']);
        $this->refresh();

        $this->assertSame([null, null], $this->rating());
    }

    public function testWhatCannotBeAnAgeIsRefused(): void
    {
        foreach ([['content_rating' => 'PG', 'rating_age' => '19'], ['content_rating' => 'PG', 'rating_age' => 'x'], ['content_rating' => 'Spooky', 'rating_age' => '']] as $fields) {
            $this->submit("admin/titles/{$this->title}/rating", $fields)->assertSessionHas('error', lang('Catalog.correction.errors.rating'));
            $this->assertSame(['PG', 10], $this->rating());
        }

        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);
    }

    public function testTheRatingCanBeGivenBackToTmdb(): void
    {
        $this->submit("admin/titles/{$this->title}/rating", ['content_rating' => 'R', 'rating_age' => '']);
        $this->submit("admin/titles/{$this->title}/rating", ['automatic' => '1']);
        $this->work();

        $this->assertSame(['PG', 10], $this->rating());
        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);
    }

    public function testOnlyAdministratorsCorrectARating(): void
    {
        $this->signIn($this->member);

        $this->submit("admin/titles/{$this->title}/rating", ['content_rating' => 'G', 'rating_age' => '0']);

        $this->assertSame(['PG', 10], $this->rating());
        $this->assertSame('[]', $this->movie('Star Wars')['locked_fields']);
    }

    /** @return array{string|null, int|null} */
    private function rating(): array
    {
        $row = $this->movie('Star Wars');

        return [$row['content_rating'], $row['rating_age'] === null ? null : (int) $row['rating_age']];
    }
}
