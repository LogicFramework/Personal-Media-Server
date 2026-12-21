<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Config\Services;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Library\Services\LibraryException;

/**
 * Grants of single movies, series and collections (PRO-04) play what they show: a file plays when
 * every movie or show it plays is given, on the web, through the API and on every stream request,
 * and nothing else of the same library does. Bob starts without any grant; the titles are in Ana's
 * library.
 *
 * @internal
 */
final class TitleGrantPlaybackTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        // Called directly below with the configuration of this test; later tests must not get it.
        Services::resetSingle('playableFiles');

        parent::tearDown();
    }

    public function testAMovieGrantPlaysThatMovieOnWebAndApiAndNoOther(): void
    {
        $given = $this->movie('Given Film');
        $other = $this->movie('Other Film');
        $this->restrictTo($this->bob, [['scope' => 'movie', 'scope_id' => $given['id']]]);
        $this->watchAs($this->bob);

        $this->page("play/{$given['file']}");
        $this->assertServed($this->started($given['file'])['url']);
        $this->assertNotFound("play/{$other['file']}");
        $this->assertProblem($this->play($other['file']), 404, 'not_found');

        $token = $this->device($this->bob);
        $this->bearer($token, 'POST', 'api/v1/playback', ['media_file_id' => $given['file'], 'capabilities' => self::BROWSER])->assertStatus(201);
        $this->assertProblem(
            $this->bearer($token, 'POST', 'api/v1/playback', ['media_file_id' => $other['file'], 'capabilities' => self::BROWSER]),
            404,
            'not_found',
        );
    }

    public function testASeriesGrantPlaysEveryEpisodeOfItsShowAndNoOther(): void
    {
        $show  = $this->show('Given Show', ['1x1', '2x1+2x2']);
        $other = $this->show('Other Show', ['1x1']);
        $movie = $this->movie('Some Film');
        $this->restrictTo($this->bob, [['scope' => 'series', 'scope_id' => $show['id']]]);
        $this->watchAs($this->bob);

        $this->assertServed($this->started($show['files']['1x1'])['url']);
        // Two episodes of the given show in one file.
        $this->assertServed($this->started($show['files']['2x2'])['url']);
        $this->assertProblem($this->play($other['files']['1x1']), 404, 'not_found');
        $this->assertProblem($this->play($movie['file']), 404, 'not_found');
    }

    public function testACollectionGrantPlaysItsMoviesAndNoOther(): void
    {
        $first      = $this->movie('Saga One');
        $later      = $this->movie('Saga Two');
        $outside    = $this->movie('Unrelated');
        $collection = $this->collection('Saga', [$first['id']]);
        $this->restrictTo($this->bob, [['scope' => 'collection', 'scope_id' => $collection]]);
        $this->watchAs($this->bob);

        $this->assertServed($this->started($first['file'])['url']);
        $this->assertProblem($this->play($later['file']), 404, 'not_found');
        $this->assertProblem($this->play($outside['file']), 404, 'not_found');

        // A movie added to the collection later plays without a new grant.
        $this->describe($later['id'], ['collection_id' => $collection]);
        $this->started($later['file']);
    }

    public function testAFilePlayingATitleOutsideTheGrantsOrNoTitleIsRefused(): void
    {
        $given = $this->show('Given Show', ['1x1']);
        $other = $this->show('Other Show', ['1x1']);
        // One file holding an episode of each show, and one that plays nothing recognized.
        $both = $this->mediaFile('Both Shows.mp4');
        $this->titles()->linkFile($both, [$given['episodes']['1x1'], $other['episodes']['1x1']], 1, null);
        $loose = $this->mediaFile('Unrecognized.mp4');
        $this->restrictTo($this->bob, [['scope' => 'series', 'scope_id' => $given['id']]]);
        $this->watchAs($this->bob);

        $this->assertProblem($this->play($both), 404, 'not_found');
        $this->assertProblem($this->play($loose), 404, 'not_found');

        // Given both shows, the shared file plays.
        $this->restrictTo($this->bob, [['scope' => 'series', 'scope_id' => $given['id']], ['scope' => 'series', 'scope_id' => $other['id']]]);
        $this->watchAs($this->bob);
        $this->started($both);
        $this->assertProblem($this->play($loose), 404, 'not_found');
    }

    public function testRevokingTheGrantStopsARunningStreamAtItsNextRequest(): void
    {
        $given = $this->movie('Given Film');
        $this->restrictTo($this->bob, [['scope' => 'movie', 'scope_id' => $given['id']]]);
        $this->watchAs($this->bob);
        $running = $this->started($given['file']);
        $this->assertServed($running['url']);

        service('accessGrants')->revokeAll((int) $this->admin->id, (int) $this->bob->id);
        $this->freshServices();

        $this->assertRefused($running['url']);
    }

    public function testADisabledLibraryOrAnAgeLimitStillStopsAGrantedTitle(): void
    {
        $given = $this->movie('Given Film');
        $this->describe($given['id'], ['content_rating' => 'R', 'rating_age' => 17]);
        $this->restrictTo($this->bob, [['scope' => 'movie', 'scope_id' => $given['id']]]);
        $this->watchAs($this->bob);
        $running = $this->started($given['file']);

        $this->db->table('account_access')->where('user_id', (int) $this->bob->id)->update(['max_age' => 12, 'allow_unrated' => 1]);
        $this->freshServices();
        $this->assertRefused($running['url']);
        $this->assertProblem($this->play($given['file']), 404, 'not_found');

        $this->db->table('account_access')->where('user_id', (int) $this->bob->id)->update(['max_age' => null]);
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => 0]);
        $this->freshServices();
        $this->assertProblem($this->play($given['file']), 404, 'not_found');
    }

    public function testEveryOtherCallerAsksTheSameQuestion(): void
    {
        $given = $this->movie('Given Film');
        $other = $this->movie('Other Film');
        $this->restrictTo($this->bob, [['scope' => 'movie', 'scope_id' => $given['id']]]);
        $actor = $this->actorOf($this->bob);

        // Subtitle search, watch together, the remote and Cast all ask PlayableFiles.
        $this->assertSame($given['file'], service('playableFiles')->find($actor, $given['file'])->id);

        try {
            service('playableFiles')->find($actor, $other['file']);
            $this->fail('A file of a title not given was found.');
        } catch (LibraryException $e) {
            $this->assertSame('unknownLibrary', $e->errorCode);
        }

        // The library itself, with the names of all its files, stays closed.
        $this->watchAs($this->bob);
        $this->assertNotFound("libraries/{$this->films->id}");
        $this->api('GET', "api/v1/libraries/{$this->films->id}")->assertStatus(404);
    }

    public function testLibraryGrantsOwnersAndAdministratorsPlayAsBefore(): void
    {
        $film  = $this->movie('Any Film');
        $loose = $this->mediaFile('Unrecognized.mp4');

        foreach ([$this->ana, $this->admin] as $account) {
            $this->watchAs($account);
            $this->started($film['file']);
            // A library grant plays files that no title claims as well.
            $this->started($loose);
        }

        $this->grantLibrary($this->bob, $this->films);
        $this->watchAs($this->bob);
        $this->started($loose);
    }
}
