<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

use Config\Pms;
use Config\Services;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Services\Artwork\ArtworkStore;
use Modules\Metadata\Services\Artwork\ArtworkSync;
use Modules\Metadata\Services\Artwork\ImageDownloader;
use Modules\Metadata\Services\Tmdb\TmdbClient;
use Modules\Metadata\Services\Tmdb\TmdbProvider;

/**
 * Wires a configured but pretend TMDB, API and image server, into the module's
 * services, with pictures kept in a throwaway cache.
 */
final class FakeTmdb
{
    public const TOKEN = 'fake-token-for-tests-0123456789';

    private const SERVICES = [
        'metadataProvider', 'titleMatcher', 'metadataSync', 'artworkSync', 'artworkStore', 'metadataRepository',
        'reviewQueue', 'catalogMetadata', 'titleArtwork', 'metadataRetention', 'metadataSearch', 'titleCorrections', 'catalogCorrection', 'titleReview', 'expectedEpisodes', 'expectedEpisodesSync', 'personLookup', 'changeWatch', 'titleFacts', 'candidateLookup', 'candidateFacts',
    ];

    public readonly RoutedTransport $api;
    public readonly RoutedTransport $pictures;
    public readonly MemoryLogger $logger;

    /** @var list<array<string, mixed>> what search finds for movies that belong to collections */
    private array $found = [];

    public function __construct(string $cachePath)
    {
        self::reset();
        $this->api      = RoutedTransport::create();
        $this->pictures = RoutedTransport::create();
        $this->logger   = new MemoryLogger();

        config(Pms::class)->cachePath = $cachePath;
        $config                       = config(Metadata::class);
        $config->tmdbToken            = self::TOKEN;
        $config->language             = 'en-US';
        $config->apiBaseUrl           = 'https://api.themoviedb.org/3/';
        $config->imageBaseUrl         = 'https://image.tmdb.org/t/p/';
        // No waiting inside a request.
        $config->maxAttempts = 1;

        $provider = new TmdbProvider(new TmdbClient($this->api, $config, $this->logger), $config);
        Services::injectMock('metadataProvider', $provider);
        Services::injectMock('metadataSearch', $provider);
        Services::injectMock('artworkSync', new ArtworkSync(
            new ImageRepository(\Config\Database::connect()),
            new ArtworkStore($cachePath),
            new ImageDownloader($this->pictures, $config),
            $provider,
            $this->logger,
            $config->refreshAfterDays,
        ));
    }

    public static function reset(): void
    {
        foreach (self::SERVICES as $name) {
            Services::resetSingle($name);
        }

        config(Metadata::class)->tmdbToken = '';
    }

    /**
     * A movie that search finds and whose details and pictures exist.
     */
    public function movie(int $id, string $title, string $date): void
    {
        $this->api->routes['search/movie'] = Fixtures::page(Fixtures::searchMovie($id, $title, $date));
        $this->api->routes["movie/{$id}"]  = [
            'id'           => $id,
            'title'        => $title,
            'release_date' => $date,
            'poster_path'  => "/poster{$id}.jpg",
        ] + Fixtures::movie();
        $this->picture("w500/poster{$id}.jpg");
        $this->picture('w1280/zqkmTXzjkAgXmEWLRsY4UpTWCeo.jpg');
    }

    /**
     * A movie of a collection. Search finds it together with the ones added
     * before; the collection has a record, a poster and a backdrop.
     */
    public function partOf(int $collectionId, string $collectionName, int $id, string $title, string $date): void
    {
        $this->found[]                     = Fixtures::searchMovie($id, $title, $date);
        $this->api->routes['search/movie'] = Fixtures::page(...$this->found);
        $this->api->routes["movie/{$id}"]  = [
            'id'                    => $id,
            'title'                 => $title,
            'release_date'          => $date,
            'poster_path'           => "/poster{$id}.jpg",
            'belongs_to_collection' => [
                'id'            => $collectionId,
                'name'          => $collectionName,
                'poster_path'   => "/collection{$collectionId}.jpg",
                'backdrop_path' => "/collectionback{$collectionId}.jpg",
            ],
        ] + Fixtures::movie();
        $this->api->routes["collection/{$collectionId}"] = [
            'id'            => $collectionId,
            'name'          => $collectionName,
            'overview'      => "All of {$collectionName}.",
            'poster_path'   => "/collection{$collectionId}.jpg",
            'backdrop_path' => "/collectionback{$collectionId}.jpg",
            'parts'         => [],
        ];
        $this->picture("w500/poster{$id}.jpg");
        $this->picture('w1280/zqkmTXzjkAgXmEWLRsY4UpTWCeo.jpg');
        $this->picture("w500/collection{$collectionId}.jpg");
        $this->picture("w1280/collectionback{$collectionId}.jpg");
    }

    public function picture(string $path): void
    {
        $image = imagecreatetruecolor(4, 6);
        ob_start();
        imagejpeg($image);
        $this->pictures->routes[$path] = (string) ob_get_clean();
    }
}
