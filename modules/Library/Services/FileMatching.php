<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Recognition\ParseRequest;
use Modules\Library\Repositories\MediaFileRepository;

/**
 * What the catalog may ask about media files. It trusts its caller: who may see
 * a library is decided by LibraryAccess.
 *
 * Files with match_status "pending" and a stored name are the durable list of
 * work for the catalog.
 */
class FileMatching
{
    public function __construct(
        private readonly MediaFileRepository $files,
        private readonly GuessItResultMapper $mapper,
    ) {
    }

    /**
     * @return list<int> ids of the libraries with files waiting
     */
    public function librariesWithPending(): array
    {
        return $this->files->librariesWithPending();
    }

    /**
     * Files of a library waiting to be linked, in the order of their ids.
     *
     * @param int $afterId only files with a higher id
     *
     * @return list<RecognizedFile>
     */
    public function pending(int $libraryId, int $afterId, int $limit): array
    {
        return array_map(
            fn (array $row): RecognizedFile => new RecognizedFile(
                (int) $row['id'],
                $libraryId,
                (int) $row['library_folder_id'],
                $row['relative_path'],
                $this->read((string) $row['parsed'], $row['relative_path'], LibraryKind::from($row['kind'])),
            ),
            $this->files->pendingOfLibrary($libraryId, $afterId, $limit),
        );
    }

    /**
     * Takes a file off the list of pending ones, if it is still as it was read.
     * Inside a transaction the file then cannot change until the end of it.
     *
     * @param float|null $confidence 0 to 1; null when nothing was linked
     *
     * @return bool false when the file moved, was removed or was handled meanwhile
     */
    public function resolve(RecognizedFile $file, MatchState $state, ?float $confidence): bool
    {
        return $this->files->resolvePending($file->id, $file->folderId, $file->relativePath, $state->value, $confidence);
    }

    /**
     * @param list<int> $fileIds
     *
     * @return array<int, FileSummary> by file id
     */
    public function summaries(array $fileIds): array
    {
        $summaries = [];

        foreach ($this->files->summaries($fileIds) as $row) {
            $path  = $row['relative_path'];
            $slash = strrpos($path, '/');

            $summaries[(int) $row['id']] = new FileSummary(
                (int) $row['id'],
                $slash === false ? $path : substr($path, $slash + 1),
                $row['status'],
                $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
            );
        }

        return $summaries;
    }

    /** The stored GuessIt result, read the way the scanner read it. */
    private function read(string $json, string $relativePath, LibraryKind $kind): ParsedName
    {
        $raw = json_decode($json, true);
        $raw = is_array($raw) ? $raw : [];

        // How the parser records a name it failed on.
        if (array_keys($raw) === ['error']) {
            return new ParsedName(ParsedKind::Unrecognized, issues: [ParseIssue::ParserError], raw: $raw);
        }

        return $this->mapper->map($raw, new ParseRequest($relativePath, $kind));
    }
}
