<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Search that tolerates typos and accents (BRW-01): the pg_trgm and unaccent
 * extensions, an immutable form of unaccent that indexes may use, and trigram
 * indexes on the folded names. Both extensions are "trusted", so the owner of
 * the database may create them.
 */
class AddTitleSearch extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Catalog', false)) {
            return;
        }

        $titles = $this->db->prefixTable('titles');

        $this->db->query('CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public');
        $this->db->query('CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA public');
        // unaccent() depends on the search path, which an index expression and a
        // restore of a dump may not. Naming the dictionary makes it immutable.
        $this->db->query(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.pms_fold(value text) RETURNS text
            LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
            AS $$ SELECT public.unaccent('public.unaccent'::regdictionary, lower(value)) $$
            SQL);
        $this->db->query("CREATE INDEX {$titles}_search ON {$titles} USING gin (public.pms_fold(search_name) public.gin_trgm_ops)");
        $this->db->query(
            "CREATE INDEX {$titles}_search_original ON {$titles} USING gin (public.pms_fold(original_name) public.gin_trgm_ops)
             WHERE original_name IS NOT NULL",
        );
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Catalog', false)) {
            return;
        }

        $titles = $this->db->prefixTable('titles');

        $this->db->query("DROP INDEX IF EXISTS {$titles}_search");
        $this->db->query("DROP INDEX IF EXISTS {$titles}_search_original");
        // Metadata's index uses the function too and is gone by now. The
        // extensions stay: something else in the database may use them.
        $this->db->query('DROP FUNCTION IF EXISTS public.pms_fold(text)');
    }
}
