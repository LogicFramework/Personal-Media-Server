<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Thumbnails;

use CodeIgniter\Database\BaseConnection;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\EpisodeStills;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Support\MediaRoots;

/**
 * One frame of the file for each episode that has no picture of its own. FFmpeg seeks to the
 * place and decodes that one frame; it only reads the file. Made in the CLI worker only.
 */
class EpisodeFrames
{
    /** Frames made by one run of the job. */
    public const BATCH = 100;

    public const WIDTH = 640;

    /** How far into the file the frame is taken: past the opening titles. */
    private const PLACE = 0.2;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProcessRunner $runner,
        private readonly MediaRoots $roots,
        private readonly string $ffmpegPath,
        private readonly string $cachePath,
        private readonly CatalogMetadata $catalog,
        private readonly EpisodeStills $stills,
        private readonly float $timeoutSeconds = 120.0,
    ) {
    }

    /** Makes the next frames; the number of episodes done. */
    public function runBatch(?callable $tick = null): int
    {
        $base = rtrim($this->cachePath, '/');

        if ($base === '' || ! is_dir($base)) {
            return 0;
        }

        $files   = $this->files();
        $sources = array_map(static fn (array $file): string => $file['source'], $files);
        $wanted  = array_slice($this->stills->wanted($sources), 0, self::BATCH);

        foreach ($wanted as $titleId) {
            $tick !== null && $tick();
            $this->stills->store($titleId, $sources[$titleId], $this->frame($files[$titleId], $base));
        }

        return count($wanted);
    }

    /**
     * The first file of each episode that can give a picture.
     *
     * @return array<int, array{path: string|null, duration_ms: int, source: string}> by episode title id
     */
    private function files(): array
    {
        $ids = $this->catalog->episodeFiles();

        if ($ids === []) {
            return [];
        }

        $rows = [];

        foreach (array_chunk(array_values(array_unique(array_merge(...$ids))), 500) as $chunk) {
            $found = $this->db->query(
                "SELECT m.id, fo.root_key, fo.relative_path AS folder, m.relative_path, m.size_bytes, m.modified_at, m.duration_ms
                 FROM {$this->db->prefixTable('media_files')} AS m
                 JOIN {$this->db->prefixTable('library_folders')} AS fo ON fo.id = m.library_folder_id
                 WHERE m.id IN ? AND m.status = 'present' AND m.probed_at IS NOT NULL AND m.duration_ms > 0
                   AND EXISTS (SELECT 1 FROM {$this->db->prefixTable('media_streams')} AS s WHERE s.media_file_id = m.id AND s.kind = 'video')",
                [$chunk],
            )->getResultArray();

            foreach ($found as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }

        $files = [];

        foreach ($ids as $titleId => $candidates) {
            foreach ($candidates as $id) {
                if (! isset($rows[$id])) {
                    continue;
                }

                $row             = $rows[$id];
                $files[$titleId] = [
                    'path'        => $this->roots->configuredPath((string) $row['root_key'], ltrim(trim((string) $row['folder'], '/') . '/' . $row['relative_path'], '/')),
                    'duration_ms' => (int) $row['duration_ms'],
                    'source'      => $id . ':' . substr(hash('sha256', $row['size_bytes'] . '|' . $row['modified_at']), 0, 12),
                ];
                break;
            }
        }

        return $files;
    }

    /**
     * @param array{path: string|null, duration_ms: int, source: string} $file
     *
     * @return string|null the picture, or null when none could be taken
     */
    private function frame(array $file, string $base): ?string
    {
        $folder = $base . '/' . MediaThumbnails::FOLDER;

        if ($file['path'] === null || ! is_file($file['path']) || (! is_dir($folder) && ! @mkdir($folder, 0775, true) && ! is_dir($folder))) {
            return null;
        }

        $partial = $folder . '/.frame-' . bin2hex(random_bytes(6)) . '.jpg';

        try {
            $result = $this->runner->run([
                $this->ffmpegPath, '-hide_banner', '-nostdin', '-v', 'error', '-threads', '1',
                // Before the input, so that FFmpeg jumps there instead of decoding up to it.
                '-ss', number_format($file['duration_ms'] * self::PLACE / 1000, 3, '.', ''),
                '-i', $file['path'], '-map', '0:v:0', '-an', '-sn', '-dn', '-frames:v', '1',
                '-vf', 'scale=iw*sar:ih,scale=' . self::WIDTH . ':-2,setsar=1',
                '-q:v', '4', '-f', 'image2', '-update', '1', $partial,
            ], timeoutSeconds: $this->timeoutSeconds, maxOutputBytes: 65_536);

            $bytes = ! $result->timedOut && $result->exitCode === 0 && is_file($partial) ? file_get_contents($partial) : false;

            return $bytes === false || $bytes === '' ? null : $bytes;
        } catch (ProcessException) {
            return null;
        } finally {
            if (is_file($partial)) {
                @unlink($partial);
            }
        }
    }
}
