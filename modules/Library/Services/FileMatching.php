<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Nfo\NfoFile;
use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Recognition\ParseRequest;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Repositories\NfoRepository;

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
        private readonly NfoRepository $nfo,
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
        $rows = $this->files->pendingOfLibrary($libraryId, $afterId, $limit);
        $nfo  = $this->nfo->ofFiles(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        return array_map(
            fn (array $row): RecognizedFile => new RecognizedFile(
                (int) $row['id'],
                $libraryId,
                (int) $row['library_folder_id'],
                $row['relative_path'],
                $this->read((string) $row['parsed'], $row['relative_path'], LibraryKind::from($row['kind'])),
                ...($nfo[(int) $row['id']] ?? [null, null]),
            ),
            $rows,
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

    public function file(int $fileId): ?FileDetail
    {
        $rows = $this->files->details([$fileId]);

        return $rows === [] ? null : $this->detail($rows[0], $this->nfo->ofFiles([$fileId])[$fileId] ?? [null, null]);
    }

    public function countInState(MatchState $state): int
    {
        return $this->files->countInMatchState($state->value);
    }

    /**
     * @return list<FileDetail> by library and path
     */
    public function inState(MatchState $state, int $limit, int $offset = 0): array
    {
        return array_map(fn (array $row): FileDetail => $this->detail($row), $this->files->details($this->files->idsInMatchState($state->value, $limit, $offset)));
    }

    /**
     * Records what a person decided about a file (REC-06): "manual" and
     * "ignored" are then left alone by scans and linking, "pending" hands the
     * file back to them.
     */
    public function decide(int $fileId, MatchState $state): void
    {
        $this->files->setMatchState($fileId, $state->value);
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

    /**
     * How sharp the picture of each file is, in the usual words: "4K",
     * "1080p". Files without a known video size are absent.
     *
     * @param list<int> $fileIds
     *
     * @return array<int, string> by file id
     */
    public function resolutions(array $fileIds): array
    {
        $found = [];

        foreach ($this->files->pictureSizes($fileIds) as $row) {
            $width  = (int) $row['width'];
            $height = (int) $row['height'];

            if ($height > 0) {
                // By width too: a wide picture is less tall than its class.
                $found[(int) $row['media_file_id']] = match (true) {
                    $width >= 3800 || $height >= 2100 => '4K',
                    $width >= 1900 || $height >= 1060 => '1080p',
                    $width >= 1260 || $height >= 700  => '720p',
                    default                           => $height . 'p',
                };
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed>       $row
     * @param array{?NfoFile, ?NfoFile} $nfo
     */
    private function detail(array $row, array $nfo = [null, null]): FileDetail
    {
        $kind = LibraryKind::from($row['kind']);

        return new FileDetail(
            (int) $row['id'],
            (int) $row['library_id'],
            $row['library_name'],
            $kind,
            rtrim($row['root_key'] . ':' . $row['folder_path'], ':'),
            $row['relative_path'],
            $row['status'],
            MatchState::from($row['match_status']),
            $row['parsed'] === null ? null : $this->read((string) $row['parsed'], $row['relative_path'], $kind),
            ...$nfo,
        );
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
