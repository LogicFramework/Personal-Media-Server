<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

/**
 * Responses shaped after the public TMDB v3 reference (read on 2026-12-04).
 * The data is invented or trimmed to the fields that matter.
 */
final class Fixtures
{
    /**
     * @return array<string, mixed>
     */
    public static function searchMovie(int $id, string $title, string $date, float $popularity = 10.0): array
    {
        return [
            'adult'             => false,
            'backdrop_path'     => null,
            'genre_ids'         => [28],
            'id'                => $id,
            'original_language' => 'en',
            'original_title'    => $title,
            'overview'          => 'Overview.',
            'popularity'        => $popularity,
            'poster_path'       => '/poster' . $id . '.jpg',
            'release_date'      => $date,
            'title'             => $title,
            'video'             => false,
            'vote_average'      => 7.1,
            'vote_count'        => 100,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function searchShow(int $id, string $name, string $date, float $popularity = 10.0): array
    {
        return [
            'adult'             => false,
            'backdrop_path'     => null,
            'genre_ids'         => [18],
            'id'                => $id,
            'origin_country'    => ['TR'],
            'original_language' => 'tr',
            'original_name'     => $name,
            'overview'          => 'Overview.',
            'popularity'        => $popularity,
            'poster_path'       => '/poster' . $id . '.jpg',
            'first_air_date'    => $date,
            'name'              => $name,
            'vote_average'      => 7.1,
            'vote_count'        => 100,
        ];
    }

    /**
     * What the same answer about a movie or show also carries, as TMDB sends it (checked
     * against real answers on 2026-12-18).
     *
     * @return array<string, mixed>
     */
    public static function extras(): array
    {
        return [
            'tagline'             => 'A long time ago.',
            'status'              => 'Returning Series',
            'original_language'   => 'tr',
            'origin_country'      => ['TR', 'US'],
            'networks'            => [['id' => 55, 'name' => 'TRT 1', 'logo_path' => '/n.png', 'origin_country' => 'TR']],
            'next_episode_to_air' => ['id' => 9, 'air_date' => '2027-01-08', 'episode_number' => 3, 'season_number' => 2],
            'external_ids'        => ['imdb_id' => 'tt0076759', 'tvdb_id' => 1],
            'videos'              => ['results' => [
                ['iso_639_1' => 'en', 'key' => 'teaser00001', 'site' => 'YouTube', 'type' => 'Teaser', 'official' => true],
                ['iso_639_1' => 'en', 'key' => 'fanmade0001', 'site' => 'YouTube', 'type' => 'Trailer', 'official' => false],
                ['iso_639_1' => 'en', 'key' => 'official001', 'site' => 'YouTube', 'type' => 'Trailer', 'official' => true],
                ['iso_639_1' => 'en', 'key' => 'vimeo000001', 'site' => 'Vimeo', 'type' => 'Trailer', 'official' => true],
            ]],
            'images' => ['logos' => [
                ['iso_639_1' => null, 'file_path' => '/plain.png', 'vote_average' => 9.0],
                ['iso_639_1' => 'en', 'file_path' => '/drawn.svg', 'vote_average' => 9.5],
                ['iso_639_1' => 'en', 'file_path' => '/english.png', 'vote_average' => 5.0],
                ['iso_639_1' => 'de', 'file_path' => '/german.png', 'vote_average' => 10.0],
            ]],
            'recommendations' => ['page' => 1, 'results' => [['id' => 603, 'media_type' => 'movie'], ['id' => 604], ['id' => 603]]],
            'translations'    => ['translations' => [
                ['iso_3166_1' => 'RO', 'iso_639_1' => 'ro', 'data' => ['title' => 'Războiul stelelor', 'name' => '', 'overview' => 'Un băiat pleacă de acasă.', 'tagline' => '']],
                ['iso_3166_1' => 'DE', 'iso_639_1' => 'de', 'data' => ['title' => 'Krieg der Sterne', 'overview' => 'Ein Junge.', 'tagline' => '']],
                ['iso_3166_1' => 'MD', 'iso_639_1' => 'ro', 'data' => ['title' => 'Altul', 'overview' => '', 'tagline' => '']],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> ...$results
     *
     * @return array<string, mixed>
     */
    public static function page(array ...$results): array
    {
        return ['page' => 1, 'results' => $results, 'total_pages' => 1, 'total_results' => count($results)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function person(int $id, string $name): array
    {
        return [
            'adult'                => false,
            'gender'               => 0,
            'id'                   => $id,
            'known_for_department' => 'Acting',
            'name'                 => $name,
            'original_name'        => $name,
            'popularity'           => 1.5,
            'profile_path'         => null,
        ];
    }

    /**
     * Movie details with appended credits and release dates.
     *
     * @return array<string, mixed>
     */
    public static function movie(): array
    {
        return [
            'id'             => 11,
            'title'          => 'Star Wars',
            'original_title' => 'Star Wars',
            'release_date'   => '1977-05-25',
            'runtime'        => 121,
            'overview'       => 'A farm boy leaves home.',
            'vote_average'   => 8.204,
            'vote_count'     => 20000,
            'poster_path'    => '/6FfCtAuVAW8XJjZ7eWeLibRLWTw.jpg',
            'backdrop_path'  => '/zqkmTXzjkAgXmEWLRsY4UpTWCeo.jpg',
            'genres'         => [['id' => 12, 'name' => 'Adventure'], ['id' => 28, 'name' => 'Action']],
            'credits'        => [
                'cast' => [self::person(2, 'Actor One') + ['cast_id' => 3, 'character' => 'Luke', 'credit_id' => 'a', 'order' => 0]],
                'crew' => [
                    self::person(1, 'George') + ['department' => 'Directing', 'job' => 'Director', 'credit_id' => 'b'],
                    self::person(1, 'George') + ['department' => 'Writing', 'job' => 'Screenplay', 'credit_id' => 'c'],
                    self::person(1, 'George') + ['department' => 'Writing', 'job' => 'Story', 'credit_id' => 'd'],
                    self::person(5, 'Composer') + ['department' => 'Sound', 'job' => 'Composer', 'credit_id' => 'e'],
                ],
            ],
            'release_dates' => [
                'results' => [
                    ['iso_3166_1' => 'DE', 'release_dates' => [['certification' => '12', 'type' => 3]]],
                    ['iso_3166_1' => 'US', 'release_dates' => [
                        ['certification' => '', 'type' => 1],
                        ['certification' => 'TV-PG', 'type' => 6],
                        ['certification' => 'PG', 'type' => 3],
                    ]],
                ],
            ],
        ];
    }

    /**
     * Series details with appended aggregate credits and content ratings.
     *
     * @return array<string, mixed>
     */
    public static function show(): array
    {
        return [
            'id'             => 1399,
            'name'           => 'Game of Thrones',
            'original_name'  => 'Game of Thrones',
            'first_air_date' => '2011-04-17',
            'overview'       => '',
            'vote_average'   => 8.4,
            'vote_count'     => 100,
            'poster_path'    => '/poster.jpg',
            'backdrop_path'  => null,
            'genres'         => [['id' => 18, 'name' => 'Drama']],
            'seasons'        => [
                ['id' => 3627, 'season_number' => 0, 'name' => 'Specials', 'air_date' => '', 'overview' => '', 'poster_path' => null, 'episode_count' => 14, 'vote_average' => 0],
                ['id' => 3624, 'season_number' => 1, 'name' => 'Season 1', 'air_date' => '2011-04-17', 'overview' => 'Winter.', 'poster_path' => '/s1.jpg', 'episode_count' => 10, 'vote_average' => 8.3],
            ],
            'aggregate_credits' => [
                'cast' => [
                    self::person(7, 'Actor Two') + [
                        'roles' => [
                            ['credit_id' => 'a', 'character' => 'Arya', 'episode_count' => 60],
                            ['credit_id' => 'b', 'character' => 'No One', 'episode_count' => 3],
                        ],
                        'total_episode_count' => 63,
                        'order'               => 4,
                    ],
                ],
                'crew' => [
                    self::person(8, 'Director') + ['department' => 'Directing', 'jobs' => [['credit_id' => 'c', 'job' => 'Director', 'episode_count' => 6]], 'total_episode_count' => 6],
                    self::person(9, 'Writer') + ['department' => 'Writing', 'jobs' => [['credit_id' => 'd', 'job' => 'Writer', 'episode_count' => 9]], 'total_episode_count' => 9],
                ],
            ],
            'content_ratings' => ['results' => [['iso_3166_1' => 'US', 'rating' => 'TV-MA']]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function episode(int $number = 1): array
    {
        return [
            'id'             => 63000 + $number,
            'season_number'  => 1,
            'episode_number' => $number,
            'name'           => 'Episode ' . $number,
            'air_date'       => '2011-04-17',
            'runtime'        => 62,
            'overview'       => 'Things happen.',
            'still_path'     => '/still.jpg',
            'vote_average'   => 0,
            'vote_count'     => 0,
            'guest_stars'    => [self::person(20, 'Guest') + ['character' => 'Rider', 'credit_id' => 'g', 'order' => 500]],
            'crew'           => [self::person(8, 'Director') + ['department' => 'Directing', 'job' => 'Director', 'credit_id' => 'h']],
        ];
    }
}
