<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

use Closure;
use CodeIgniter\Events\Events;
use Modules\Jobs\Services\Exceptions\JobCancelled;
use Modules\Jobs\Services\Exceptions\JobInterrupted;
use Modules\Library\Events\LibraryChanges;
use Modules\Library\Nfo\NfoDiscovery;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Recognition\FilenameParser;
use Modules\Library\Recognition\ParserException;
use Modules\Library\Recognition\ParseRequest;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Services\Library;
use Modules\Library\Services\MediaFileRecord;
use Modules\Library\Subtitles\ExternalSubtitleFinder;
use Modules\Library\Subtitles\SubtitleDiscoveryException;
use Modules\Library\Support\MediaRoots;
use Throwable;

/**
 * Brings the media_files of one library in line with its folders. Media are only
 * ever read. Nothing is deleted: what cannot be found is marked missing, and
 * what cannot be examined is left as it was (LIB-05, LIB-06, LIB-10).
 *
 * CLI only, because it runs FFprobe and GuessIt.
 */
class LibraryScanner
{
    public function __construct(
        private readonly LibraryRepository $libraries,
        private readonly MediaFileRepository $files,
        private readonly MediaRoots $roots,
        private readonly FolderWalker $walker,
        private readonly Fingerprinter $fingerprinter,
        private readonly MediaProber $prober,
        private readonly FilenameParser $parser,
        private readonly ExternalSubtitleFinder $subtitles,
        private readonly int $batchSize = 100,
        /** Null: NFO files are neither read nor forgotten. */
        private readonly ?NfoDiscovery $nfo = null,
    ) {
    }

    /**
     * @param list<int>               $acceptEmpty Ids of the folders somebody confirmed to have
     *                                             emptied on purpose. Every other folder that is
     *                                             unexpectedly empty keeps its entries.
     * @param Closure(int, string=): void|null $tick Called often with the progress in percent and a note on
     *                                             the part of the scan ('reading|done|total'); may throw to stop.
     *
     * @return ScanSummary|null null when the library is gone or disabled
     */
    public function scan(int $libraryId, ScanKind $kind, array $acceptEmpty = [], ?Closure $tick = null): ?ScanSummary
    {
        $library = $this->libraries->find($libraryId);

        if ($library === null || ! $library->enabled) {
            return null;
        }

        $tick ??= static function (int $percent): void {};
        $runId   = $this->libraries->startRun($library->id, $kind);
        $summary = new ScanSummary();

        try {
            $this->run($library, $kind, $acceptEmpty, $tick, $summary);
        } catch (Throwable $e) {
            $summary->status = $e instanceof JobCancelled || $e instanceof JobInterrupted
                ? ScanStatus::Cancelled
                : ScanStatus::Failed;

            if ($summary->status === ScanStatus::Failed) {
                $summary->error($e::class . ': ' . $e->getMessage());
            }

            $this->libraries->finishRun($runId, $library->id, $summary);

            throw $e;
        }

        $this->libraries->finishRun($runId, $library->id, $summary);

        return $summary;
    }

    /**
     * @param list<int>                   $acceptEmpty
     * @param Closure(int, string=): void $tick
     */
    private function run(Library $library, ScanKind $kind, array $acceptEmpty, Closure $tick, ScanSummary $summary): void
    {
        // A sign of life that also says which part of the scan is going on.
        $alive = static fn (string $note): Closure => static fn () => $tick(0, $note);
        $known = [];

        foreach ($this->files->ofLibrary($library->id) as $record) {
            $known[$record->folderId][$record->relativePath] = $record;
        }

        $paths      = []; // Folder id => absolute path, for the folders that could be examined.
        $found      = []; // Folder id => relative path => FoundFile.
        $walks      = []; // Folder id => WalkResult.
        $incomplete = false;

        foreach ($this->libraries->folders($library->id) as $folder) {
            $resolved = $this->roots->resolveFolder($folder->rootKey, $folder->relativePath);
            $walk     = $resolved === null ? null : $this->walker->walk($resolved, $alive('walking'));

            if ($walk === null) {
                $summary->error('Folder is unavailable, nothing was changed: ' . $folder->label());
                $incomplete = true;

                continue;
            }

            $expected = array_filter($known[$folder->id] ?? [], static fn (MediaFileRecord $r): bool => ! $r->isMissing());

            // An unmounted disk looks exactly like this (LIB-05).
            if ($walk->files === [] && $expected !== [] && ! in_array($folder->id, $acceptEmpty, true)) {
                $summary->error('Folder is unexpectedly empty, nothing was changed: ' . $folder->label());
                $incomplete = true;

                continue;
            }

            foreach ($walk->errors as $error) {
                $summary->error($error);
            }

            if ($walk->unknown !== []) {
                $incomplete = true;

                foreach (array_keys($known[$folder->id] ?? []) as $path) {
                    if ($walk->isUnknown((string) $path)) {
                        unset($known[$folder->id][$path]);
                    }
                }
            }

            $paths[$folder->id] = $resolved->path;
            $found[$folder->id] = $walk->files;
            $walks[$folder->id] = $walk;
            $summary->seen += count($walk->files);
        }

        [$present, $moved] = $this->applyDifferences($library, $known, $paths, $found, $alive('registering'), $summary);

        $this->discoverSubtitles($present, $paths, $alive('subtitles'), $summary);

        if ($this->nfo !== null) {
            // Before recognition, so that new files are linked with their NFO at once.
            $handed = $this->nfo->discover($library->id, $present, $paths, $walks, $alive('nfo'), $summary);
            $this->announce(new LibraryChanges($library->id, changed: $handed));
        }
        $this->process($library, $kind, $present, $moved, $paths, $tick, $summary);

        $summary->status = $incomplete ? ScanStatus::Incomplete : ScanStatus::Completed;
    }

    /**
     * Records new, changed, moved, missing and returned files in one transaction.
     *
     * @param array<int, array<array-key, MediaFileRecord>> $known
     * @param array<int, string>                            $paths
     * @param array<int, array<array-key, FoundFile>>       $found
     * @param Closure(): void                               $alive
     *
     * @return array{array<int, array{int, FoundFile}>, array<int, true>} The files now present
     *                                                                    (id => folder id, file)
     *                                                                    and the ids that moved.
     */
    private function applyDifferences(Library $library, array $known, array $paths, array $found, Closure $alive, ScanSummary $summary): array
    {
        $present = $new = $changed = $restored = $gone = $candidates = [];

        foreach ($found as $folderId => $files) {
            foreach ($files as $path => $file) {
                $record = $known[$folderId][$path] ?? null;

                if ($record === null) {
                    $alive();
                    $new[] = [$folderId, $file, $this->fingerprinter->fingerprint($paths[$folderId] . '/' . $file->relativePath)];

                    continue;
                }

                $present[$record->id] = [$folderId, $file];

                if ($record->size !== $file->size || $record->modifiedAt !== $file->modifiedAt) {
                    $alive();
                    $changed[] = [$record->id, $file, $this->fingerprinter->fingerprint($paths[$folderId] . '/' . $file->relativePath)];
                } elseif ($record->isMissing()) {
                    $restored[] = $record->id;
                }
            }
        }

        // Candidates for a move: files that have just disappeared, and those already missing.
        foreach ($known as $folderId => $records) {
            foreach ($records as $path => $record) {
                if (isset($found[$folderId][$path])) {
                    continue;
                }

                $disappeared = ! $record->isMissing() && isset($found[$folderId]);

                if ($disappeared) {
                    $gone[$record->id] = true;
                }

                if ($disappeared || $record->isMissing()) {
                    $candidates[] = $record;
                }
            }
        }

        $moves = $this->matchMoves($candidates, $new);
        $moved = [];

        $this->files->transaction(function () use ($moves, &$new, &$gone, &$moved, &$present, $changed, $restored): void {
            foreach ($moves as $id => $index) {
                [$folderId, $file] = $new[$index];
                $this->files->move($id, $folderId, $file);
                $present[$id] = [$folderId, $file];
                $moved[$id]   = true;
                unset($new[$index], $gone[$id]);
            }

            foreach ($new as [$folderId, $file, $fingerprint]) {
                $present[$this->files->insert($folderId, $file, $fingerprint)] = [$folderId, $file];
            }

            foreach ($changed as [$id, $file, $fingerprint]) {
                $this->files->markChanged($id, $file, $fingerprint);
            }

            foreach ($restored as $id) {
                $this->files->restore($id);
            }

            $this->files->markMissing(array_keys($gone));
        });

        $summary->added   = count($new);
        $summary->changed = count($changed);
        $summary->moved   = count($moved);
        $summary->missing = count($gone);

        $this->announce(new LibraryChanges($library->id, missing: array_keys($gone), restored: $restored));

        return [$present, $moved];
    }

    /**
     * Pairs disappeared files with new ones of the same content (LIB-07). A pair
     * is only made when there is no doubt: one file on each side, or one on each
     * side with the same file name.
     *
     * @param list<MediaFileRecord>                $candidates
     * @param list<array{int, FoundFile, ?string}> $new
     *
     * @return array<int, int> media file id => index in $new
     */
    private function matchMoves(array $candidates, array $new): array
    {
        $old = $fresh = [];

        foreach ($candidates as $record) {
            if ($record->fingerprint !== null) {
                $old[$record->fingerprint][$record->id] = $this->fileName($record->relativePath);
            }
        }

        foreach ($new as $index => [, $file, $fingerprint]) {
            if ($fingerprint !== null && isset($old[$fingerprint])) {
                $fresh[$fingerprint][$index] = $this->fileName($file->relativePath);
            }
        }

        $moves = [];

        foreach ($fresh as $fingerprint => $targets) {
            $sources = $old[$fingerprint];

            foreach ($sources as $id => $name) {
                $sameSource = array_keys($sources, $name, true);
                $sameTarget = array_keys($targets, $name, true);

                if (count($sameSource) === 1 && count($sameTarget) === 1) {
                    $moves[$id] = $sameTarget[0];
                    unset($sources[$id], $targets[$sameTarget[0]]);
                }
            }

            if (count($sources) === 1 && count($targets) === 1) {
                $moves[array_key_first($sources)] = array_key_first($targets);
            }
        }

        return $moves;
    }

    /**
     * Looks for subtitle files next to every present video: they can come and go
     * without the video changing.
     *
     * @param array<int, array{int, FoundFile}> $present
     * @param array<int, string>                $paths
     * @param Closure(): void                   $alive
     */
    private function discoverSubtitles(array $present, array $paths, Closure $alive, ScanSummary $summary): void
    {
        $directories = [];

        foreach ($present as $id => [$folderId, $file]) {
            $name   = $this->fileName($file->relativePath);
            $prefix = substr($file->relativePath, 0, strlen($file->relativePath) - strlen($name));

            $directories[$folderId][$prefix][$id] = $name;
        }

        $stored = $this->files->filesWithExternalSubtitles(array_keys($present));

        foreach ($directories as $folderId => $prefixes) {
            foreach ($prefixes as $prefix => $videos) {
                $alive();
                $prefix = (string) $prefix;

                try {
                    $results = $this->subtitles->findForVideos(rtrim($paths[$folderId] . '/' . $prefix, '/'), array_values($videos));
                } catch (SubtitleDiscoveryException $e) {
                    // Not the same as "no subtitles": the rows stay.
                    $summary->error($e->getMessage());

                    continue;
                }

                foreach ($videos as $id => $name) {
                    $video = $paths[$folderId] . '/' . $prefix . $name;
                    clearstatcache(true, $video);

                    // Most videos have none and had none: nothing to compare. And a video
                    // that has just disappeared says nothing about its subtitles.
                    if (($results[$name] !== [] || isset($stored[$id])) && is_file($video)) {
                        $this->files->transaction(fn () => $this->files->storeExternalSubtitles($id, $prefix, $results[$name]));
                    }
                }
            }
        }
    }

    /**
     * Reads the streams of new and changed files and recognizes names, in batches.
     * Each batch is announced once stored.
     *
     * @param array<int, array{int, FoundFile}> $present
     * @param array<int, true>                  $moved
     * @param array<int, string>                $paths
     * @param Closure(int, string=): void        $tick
     */
    private function process(Library $library, ScanKind $kind, array $present, array $moved, array $paths, Closure $tick, ScanSummary $summary): void
    {
        $work = [];

        foreach ($this->files->ofLibrary($library->id) as $record) {
            if (isset($present[$record->id])
                && ($kind === ScanKind::Full || ! $record->isProbed || ! $record->isParsed || isset($moved[$record->id]))) {
                $work[] = $record;
            }
        }

        $done           = 0;
        $parserReported = false;

        foreach (array_chunk($work, max(1, $this->batchSize)) as $batch) {
            $probed = $requests = $parsed = $vanished = [];

            foreach ($batch as $record) {
                $tick(intdiv($done * 100, count($work)), 'reading|' . $done . '|' . count($work));
                ++$done;

                if ($kind === ScanKind::Full || ! $record->isProbed) {
                    [$folderId] = $present[$record->id];
                    $outcome    = $this->probe($record, $paths[$folderId] . '/' . $record->relativePath, $tick, $summary);

                    // Gone since it was listed: the next scan decides what that means.
                    if ($outcome === null) {
                        $vanished[$record->id] = true;

                        continue;
                    }

                    if ($outcome) {
                        $probed[$record->id] = true;
                    }
                }

                if ($kind === ScanKind::Full || ! $record->isParsed || isset($moved[$record->id])) {
                    $requests[$record->id] = new ParseRequest($record->relativePath, $library->kind);
                }
            }

            if ($requests !== []) {
                $tick(intdiv($done * 100, count($work)), 'recognizing|' . $done . '|' . count($work));

                try {
                    $parsed = $this->parser->parseBatch($requests);
                } catch (ParserException $e) {
                    // `parsed` stays empty, so the next scan tries again.
                    if (! $parserReported) {
                        $summary->error($e->getMessage());
                        $parserReported = true;
                    }
                }

                $this->files->transaction(function () use ($parsed): void {
                    foreach ($parsed as $id => $name) {
                        $this->files->storeParsed($id, $name);
                    }
                });
            }

            $added = $changed = $renamed = [];

            foreach ($batch as $record) {
                if (isset($vanished[$record->id])) {
                    continue;
                }

                if (isset($moved[$record->id])) {
                    $renamed[] = $record->id;
                } elseif (! $record->isParsed) {
                    if (isset($parsed[$record->id])) {
                        $added[] = $record->id;
                    }
                } elseif (isset($probed[$record->id])) {
                    $changed[] = $record->id;
                }
            }

            $this->announce(new LibraryChanges($library->id, added: $added, changed: $changed, moved: $renamed));
        }
    }

    /**
     * Stores the streams of one file. A file that cannot be read is recorded and
     * the scan goes on (LIB-08); a prober that cannot run ends the scan.
     *
     * @param Closure(int, string=): void $tick
     *
     * @return bool|null true when the file was examined, false when it could not be
     *                   opened, null when it has disappeared
     */
    private function probe(MediaFileRecord $record, string $path, Closure $tick, ScanSummary $summary): ?bool
    {
        if ($record->fingerprint === null && ($fingerprint = $this->fingerprinter->fingerprint($path)) !== null) {
            $this->files->setFingerprint($record->id, $fingerprint);
        }

        try {
            $info = $this->prober->probe($path);
        } catch (ProbeException $e) {
            // A worker being stopped can also kill FFprobe: that is not the file's fault.
            $tick(0);
            clearstatcache(true, $path);

            if (! is_file($path)) {
                $summary->error('File disappeared during the scan: ' . $record->relativePath);

                return null;
            }

            $examined = is_readable($path);
            $this->files->transaction(fn () => $this->files->storeProbeFailure($record->id, $e->getMessage(), $examined));
            $summary->error($record->relativePath . ': ' . $e->getMessage());

            return $examined;
        }

        $this->files->transaction(fn () => $this->files->storeProbe($record->id, $info));

        return true;
    }

    private function announce(LibraryChanges $changes): void
    {
        if (! $changes->isEmpty()) {
            Events::trigger(LibraryChanges::EVENT, $changes);
        }
    }

    // basename() depends on the locale and mangles non-ASCII names.
    private function fileName(string $relativePath): string
    {
        $slash = strrpos($relativePath, '/');

        return $slash === false ? $relativePath : substr($relativePath, $slash + 1);
    }
}
