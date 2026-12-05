<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use Closure;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Services\MetadataProvider;
use Psr\Log\LoggerInterface;

/**
 * Keeps the local pictures in step with the images table (MET-02).
 */
class ArtworkSync
{
    private const BATCH = 100;

    public function __construct(
        private readonly ImageRepository $images,
        private readonly ArtworkStore $store,
        private readonly ImageDownloader $downloader,
        private readonly MetadataProvider $provider,
        private readonly LoggerInterface $logger,
        private readonly int $refreshAfterDays,
    ) {
    }

    /**
     * Downloads every waiting picture, and again those that are getting old.
     *
     * @param Closure(): void $tick called before each one; may throw to stop
     *
     * @return int number of pictures stored
     *
     * @throws RateLimitedException
     * @throws ProviderUnavailableException
     */
    public function download(Closure $tick): int
    {
        $stored = 0;
        $seen   = [];

        while (($batch = array_filter($this->images->waiting(self::BATCH, $this->refreshAfterDays), static fn (array $row): bool => ! isset($seen[$row['id']]))) !== []) {
            foreach ($batch as $image) {
                $tick();
                $seen[$image['id']] = true;

                try {
                    $url  = $this->provider->imageUrl($image['remote_path'], ImageKind::from($image['kind']));
                    $file = $this->store->write(
                        $image['title_id'] . '|' . $image['kind'] . '|' . $image['remote_path'],
                        $this->downloader->download($url),
                    );
                    $this->images->stored($image['id'], $file['name'], $file['width'], $file['height']);
                    $stored++;
                } catch (NotFoundException | InvalidResponseException $e) {
                    // Asking again would give the same; a refresh records it anew.
                    $this->logger->warning("Picture of title {$image['title_id']} dropped: {$e->getMessage()}");
                    $this->images->delete($image['id']);
                } catch (RateLimitedException | ProviderUnavailableException $e) {
                    $this->images->touch($image['id']);

                    throw $e;
                }
            }
        }

        return $stored;
    }

    public function hasWaiting(): bool
    {
        return $this->images->waiting(1, $this->refreshAfterDays) !== [];
    }

    /**
     * Queues pictures whose file disappeared, for example with the cache, and
     * deletes files that nothing refers to.
     */
    public function maintain(): void
    {
        $names = $this->images->localNames();

        foreach ($names as $name => $id) {
            if (! $this->store->exists($name)) {
                $this->images->lost($id);
                unset($names[$name]);
            }
        }

        $this->store->sweep($names);
    }
}
