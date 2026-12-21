<?php

declare(strict_types=1);

namespace Modules\Browse\Tests\Support;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Catalog\Services\TitleKey;
use Modules\Library\Services\Library;

/**
 * Libraries of two accounts with titles written directly, and the pages as a
 * browser reads them.
 */
abstract class BrowseTestCase extends ActivityTestCase
{
    protected Library $bobs;

    private int $facts = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bobs = $this->libraryOf($this->bob, 'bob', 'bob/films');
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (
            [
            'catalogBrowser', 'titleArtwork', 'catalogMetadata', 'titleFacts', 'profileLists', 'stateOverview',
            'titleCards', 'titleList', 'homeContent', 'apiPresenter', 'titlePages', 'searchResults', 'catalogCollections', 'collectionCards',
            'collectionPages', 'titleDocuments', 'mediaDetails', 'tasteMarks', 'candidateFacts', 'suggestions', 'suggestionBuilder', 'suggestionRuns', 'suggestionPages', 'personLookup', 'candidateLookup', 'candidatePosters',
            ] as $name
        ) {
            Services::resetSingle($name);
        }
    }

    /**
     * Sets columns of a title; a new name is also what is searched and sorted by.
     *
     * @param array<string, mixed> $values
     */
    protected function describe(int $titleId, array $values): void
    {
        if (isset($values['name'])) {
            $values += ['search_name' => TitleKey::of($values['name']), 'sort_name' => TitleKey::of($values['name'])];
        }

        $this->db->table('titles')->where('id', $titleId)->update($values);
    }

    /** A genre as a metadata source gave it to a title. */
    protected function genre(int $titleId, string $name): int
    {
        $row = $this->db->table('genres')->where('name', $name)->get()->getRowArray();

        if ($row === null) {
            $this->db->table('genres')->insert(['tmdb_id' => ++$this->facts, 'name' => $name, 'fetched_at' => '2026-12-01 00:00:00+00']);
            $row = ['id' => $this->db->insertID()];
        }

        $this->db->table('title_genres')->insert(['title_id' => $titleId, 'genre_id' => $row['id']]);
        $this->describe($titleId, ['metadata_status' => 'matched']);

        return (int) $row['id'];
    }

    /** An actor as a metadata source credits one. */
    protected function actor(int $titleId, string $name, string $character = 'Someone'): void
    {
        $row = $this->db->table('people')->where('name', $name)->get()->getRowArray();

        if ($row === null) {
            $this->db->table('people')->insert(['tmdb_id' => ++$this->facts, 'name' => $name, 'fetched_at' => '2026-12-01 00:00:00+00']);
            $row = ['id' => $this->db->insertID()];
        }

        $this->db->table('credits')->insert(['title_id' => $titleId, 'person_id' => $row['id'], 'role' => 'actor', 'character_name' => $character, 'position' => 1]);
        $this->describe($titleId, ['metadata_status' => 'matched']);
    }

    /**
     * A collection as a metadata source puts movies together.
     *
     * @param list<int> $movieIds
     *
     * @return int the id of the collection
     */
    protected function collection(string $name, array $movieIds, ?string $overview = null): int
    {
        $this->db->table('collections')->insert([
            'tmdb_id'     => ++$this->facts,
            'name'        => $name,
            'sort_name'   => TitleKey::of($name),
            'search_name' => TitleKey::of($name),
            'overview'    => $overview,
            'fetched_at'  => '2026-12-01 00:00:00+00',
        ]);
        $id = (int) $this->db->insertID();

        foreach ($movieIds as $movieId) {
            $this->db->table('titles')->where('id', $movieId)->update(['collection_id' => $id, 'collection_checked' => true]);
        }

        return $id;
    }

    /** The HTML of a page that must be there. */
    protected function page(string $path): string
    {
        [$path, $query] = explode('?', $path, 2) + [1 => ''];
        parse_str($query, $params);
        $response = $this->send('GET', $path, $params === [] ? null : $params);
        $response->assertStatus(200);

        return (string) $response->response()->getBody();
    }

    /** What a list or the search found: the part the filters replace. */
    protected function results(string $path): string
    {
        $html  = $this->page($path);
        $start = strpos($html, '<div id="results">');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, '</main>') - $start);
    }

    /**
     * @return list<string> the card names of a part of a page, in order
     */
    protected function names(string $html): array
    {
        preg_match_all('/<span class="pms-card-title" dir="auto">([^<]*)<\/span>/', $html, $found);

        return array_map(static fn (string $name): string => html_entity_decode($name, ENT_QUOTES | ENT_HTML5), $found[1]);
    }

    protected function assertNotFound(string $path): void
    {
        try {
            $this->visit($path)->assertStatus(404);
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    protected function assertSubmitNotFound(string $path, array $fields): void
    {
        try {
            $this->submit($path, $fields)->assertStatus(404);
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    /** Takes back the grant of one library. */
    protected function revokeLibrary(User $member, Library $library): void
    {
        foreach (service('accessGrants')->all((int) $member->id) as $grant) {
            if ($grant['scope'] === 'library' && (int) $grant['scope_id'] === $library->id && $grant['revoked_at'] === null) {
                service('accessGrants')->revoke((int) $this->admin->id, (int) $grant['id']);
            }
        }
    }

    /** Lets a member see a library, the only way a library is seen now. */
    protected function grantLibrary(User $member, Library $library): void
    {
        service('accessGrants')->add((int) $member->id, [['scope' => 'library', 'scope_id' => $library->id]], null, null, 'test');
    }
}
