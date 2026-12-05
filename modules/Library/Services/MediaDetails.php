<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Repositories\Repository;

/**
 * Read access to one media file with its folder, streams and subtitles, and the
 * cache state of a converted subtitle.
 */
class MediaDetails extends Repository
{
    /**
     * @return array<string, mixed>|null the media_files row with library_id, root_key and folder_path
     */
    public function file(int $id): ?array
    {
        return $this->row(
            'SELECT f.id, f.relative_path, f.status, f.container, f.duration_ms, f.probed_at,
                    d.library_id, d.root_key, d.relative_path AS folder_path
             FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             WHERE f.id = ?',
            [$id],
        );
    }

    /**
     * @return list<array<string, mixed>> media_streams rows in file order
     */
    public function streams(int $fileId): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('media_streams') . ' WHERE media_file_id = ? ORDER BY stream_index', [$fileId]);
    }

    /**
     * @return list<array<string, mixed>> subtitles rows
     */
    public function subtitles(int $fileId): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('subtitles') . ' WHERE media_file_id = ? ORDER BY id', [$fileId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function subtitle(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('subtitles') . ' WHERE id = ?', [$id]);
    }

    public function setSubtitleCache(int $id, string $status, ?string $name = null): void
    {
        $this->execute(
            'UPDATE ' . $this->table('subtitles') . ' SET cache_status = ?, cache_name = ?, updated_at = now() WHERE id = ?',
            [$status, $name, $id],
        );
    }
}
