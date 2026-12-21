<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryService;
use Modules\Library\Support\MediaRoots;

/**
 * What Sonarr, Radarr or a script asks for when it calls the scan trigger (ADM-08): which libraries
 * to scan after a file arrived. Only strings are compared; nothing on disk is looked at or written.
 *
 * A path below a library folder scans that library. Paths inside the container of Sonarr or Radarr
 * often differ from the server's, so a path that matches no folder scans every enabled library of
 * the kind the sender deals in (shows for Sonarr, movies for Radarr, all for a plain path).
 */
final class ScanTrigger
{
    /** What the request names: a path or none, and the kind of title it is about. */
    public const KIND_SHOWS  = 'shows';
    public const KIND_MOVIES = 'movies';
    public const KIND_ANY    = 'any';

    public function __construct(
        private readonly LibraryService $libraries,
        private readonly MediaRoots $roots,
    ) {
    }

    /**
     * Reads a body of the form `{"path": "..."}` or the webhook of Sonarr or Radarr.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array{test: bool, kind: string, paths: list<string>}
     */
    public static function parse(array $body): array
    {
        $event = is_string($body['eventType'] ?? null) ? $body['eventType'] : '';
        $paths = [];
        $kind  = self::KIND_ANY;

        if (is_array($body['series'] ?? null)) {
            $kind  = self::KIND_SHOWS;
            $paths = [self::below($body['series']['path'] ?? null, $body['episodeFile'] ?? null), self::text($body['series']['path'] ?? null)];
        } elseif (is_array($body['movie'] ?? null)) {
            $kind  = self::KIND_MOVIES;
            $paths = [self::below($body['movie']['folderPath'] ?? null, $body['movieFile'] ?? null), self::text($body['movie']['folderPath'] ?? null)];
        } else {
            $paths = [self::text($body['path'] ?? null)];
        }

        return [
            'test'  => strcasecmp($event, 'Test') === 0,
            'kind'  => $kind,
            'paths' => array_values(array_unique(array_filter(array_map(self::clean(...), $paths), static fn (?string $path): bool => $path !== null))),
        ];
    }

    /**
     * Queues an incremental scan of each library the request concerns. A scan that is already
     * queued or running is not added twice (LibraryService::requestScan()).
     *
     * @param array{kind: string, paths: list<string>} $request from parse()
     *
     * @return list<int> ids of the libraries scanned
     */
    public function scan(array $request): array
    {
        $ids = $this->librariesFor($request);

        foreach ($ids as $id) {
            $this->libraries->requestScan($id);
        }

        return $ids;
    }

    /**
     * @param array{kind: string, paths: list<string>} $request
     *
     * @return list<int>
     */
    public function librariesFor(array $request): array
    {
        $enabled = array_values(array_filter($this->libraries->all(), static fn (Library $library): bool => $library->enabled));
        $matched = [];

        foreach ($enabled as $library) {
            foreach ($this->libraries->folders($library->id) as $folder) {
                $root = $this->roots->configuredPath($folder->rootKey, $folder->relativePath);

                foreach ($root === null ? [] : $request['paths'] as $path) {
                    if (self::isWithin($path, $root)) {
                        $matched[$library->id] = $library->id;
                    }
                }
            }
        }

        if ($matched !== []) {
            return array_values($matched);
        }

        $kinds = match ($request['kind']) {
            self::KIND_SHOWS  => [LibraryKind::Shows, LibraryKind::Mixed],
            self::KIND_MOVIES => [LibraryKind::Movies, LibraryKind::Mixed],
            default           => LibraryKind::cases(),
        };

        return array_values(array_map(
            static fn (Library $library): int => $library->id,
            array_filter($enabled, static fn (Library $library): bool => in_array($library->kind, $kinds, true)),
        ));
    }

    /** Whether $path is $folder or lies below it. */
    public static function isWithin(string $path, string $folder): bool
    {
        $folder = rtrim($folder, '/');

        return $folder === '' || $path === $folder || str_starts_with($path, $folder . '/');
    }

    /** The file of a webhook, made absolute with the folder of its series or movie when needed. */
    private static function below(mixed $folder, mixed $file): ?string
    {
        if (! is_array($file)) {
            return null;
        }

        $path = self::text($file['path'] ?? null) ?? self::text($file['relativePath'] ?? null);
        $base = self::text($folder);

        if ($path === null || str_starts_with($path, '/') || $base === null) {
            return $path;
        }

        return rtrim($base, '/') . '/' . $path;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= 4096 ? $value : null;
    }

    /**
     * An absolute path with Windows separators turned and repeated or trailing slashes removed;
     * null for one that is relative, climbs with "..", or holds a control character.
     */
    private static function clean(?string $path): ?string
    {
        if ($path === null || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        $path = (string) preg_replace('~/+~', '/', str_replace('\\', '/', $path));

        if (! str_starts_with($path, '/') || in_array('..', explode('/', $path), true) || in_array('.', explode('/', $path), true)) {
            return null;
        }

        return rtrim($path, '/') ?: '/';
    }
}
