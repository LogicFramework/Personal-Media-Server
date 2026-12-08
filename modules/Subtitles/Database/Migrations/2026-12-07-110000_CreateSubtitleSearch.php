<?php

declare(strict_types=1);

namespace Modules\Subtitles\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Subtitles found on the internet (docs/DATABASE.md, Subtitle search): the
 * `downloaded` source of `subtitles`, cached searches and the downloads asked for.
 */
class CreateSubtitleSearch extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Subtitles', true)) {
            return;
        }

        $subtitles = $this->db->prefixTable('subtitles');
        $files     = $this->db->prefixTable('media_files');
        $profiles  = $this->db->prefixTable('profiles');
        $searches  = $this->db->prefixTable('subtitle_searches');
        $downloads = $this->db->prefixTable('subtitle_downloads');

        $this->db->query("ALTER TABLE {$subtitles} DROP CONSTRAINT subtitles_source_check");
        $this->db->query("ALTER TABLE {$subtitles} DROP CONSTRAINT subtitles_check");
        $this->db->query("ALTER TABLE {$subtitles} ADD CONSTRAINT subtitles_source_check CHECK (source IN ('embedded', 'external', 'downloaded'))");
        $this->db->query(<<<SQL
            ALTER TABLE {$subtitles} ADD CONSTRAINT subtitles_check CHECK (
                (source = 'embedded' AND stream_index IS NOT NULL AND relative_path IS NULL)
                OR (source IN ('external', 'downloaded') AND stream_index IS NULL AND relative_path IS NOT NULL)
            )
            SQL);
        $this->db->query("CREATE UNIQUE INDEX {$subtitles}_downloaded ON {$subtitles} (media_file_id, relative_path) WHERE source = 'downloaded'");

        $this->db->query(<<<SQL
            CREATE TABLE {$searches} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                media_file_id bigint NOT NULL REFERENCES {$files} (id) ON DELETE CASCADE,
                provider text NOT NULL,
                language text NOT NULL,
                query jsonb NOT NULL,
                status text NOT NULL CHECK (status IN ('pending', 'ready', 'failed')),
                error_code text,
                results jsonb NOT NULL DEFAULT '[]',
                requested_at timestamptz NOT NULL DEFAULT now(),
                fetched_at timestamptz,
                UNIQUE (media_file_id, provider, language)
            )
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$downloads} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                media_file_id bigint NOT NULL REFERENCES {$files} (id) ON DELETE CASCADE,
                profile_id bigint REFERENCES {$profiles} (id) ON DELETE SET NULL,
                provider text NOT NULL,
                candidate_id text NOT NULL,
                language text NOT NULL,
                candidate jsonb NOT NULL,
                status text NOT NULL CHECK (status IN ('queued', 'ready', 'failed')),
                error_code text,
                subtitle_id bigint REFERENCES {$subtitles} (id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->db->query("CREATE INDEX {$downloads}_file ON {$downloads} (media_file_id, provider, candidate_id)");
        $this->db->query("CREATE INDEX {$downloads}_created ON {$downloads} (created_at)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Subtitles', true)) {
            return;
        }

        $subtitles = $this->db->prefixTable('subtitles');

        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('subtitle_downloads'));
        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('subtitle_searches'));
        $this->db->query("DELETE FROM {$subtitles} WHERE source = 'downloaded'");
        $this->db->query("DROP INDEX IF EXISTS {$subtitles}_downloaded");
        $this->db->query("ALTER TABLE {$subtitles} DROP CONSTRAINT subtitles_source_check");
        $this->db->query("ALTER TABLE {$subtitles} DROP CONSTRAINT subtitles_check");
        $this->db->query("ALTER TABLE {$subtitles} ADD CONSTRAINT subtitles_source_check CHECK (source IN ('embedded', 'external'))");
        $this->db->query(<<<SQL
            ALTER TABLE {$subtitles} ADD CONSTRAINT subtitles_check CHECK (
                (source = 'embedded' AND stream_index IS NOT NULL AND relative_path IS NULL)
                OR (source = 'external' AND stream_index IS NULL AND relative_path IS NOT NULL)
            )
            SQL);
    }
}
