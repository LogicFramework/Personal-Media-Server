<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What else TMDB says about a person: their IMDb id and every movie and show they are credited
 * in, on this server or not. It comes with the record that a visit to their page asks for.
 *
 * People whose record was already fetched are asked about once more on the next visit to their
 * page, so that they get it too; what is known about them stays shown until then.
 */
final class AddPersonFilmography extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE people ADD COLUMN imdb_id TEXT');
        $this->db->query('ALTER TABLE people ADD COLUMN filmography TEXT CHECK (filmography IS NULL OR json_valid(filmography))');
        $this->db->query('UPDATE people SET details_fetched_at = NULL, details_attempted_at = NULL WHERE details_fetched_at IS NOT NULL');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE people DROP COLUMN filmography');
        $this->db->query('ALTER TABLE people DROP COLUMN imdb_id');
    }
}
