<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The content rating of a title the server does not have, with the country it is of, so that
 * suggestions follow a member's highest age rating (PRO-05). It comes with the title's own
 * record: `full_fetched_at` says whether TMDB was asked, so a title without a rating is told from
 * one not asked about. Own records fetched before are asked for once more.
 */
final class AddCandidateRatings extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE tmdb_candidates ADD COLUMN content_rating TEXT NULL');
        $this->db->query('ALTER TABLE tmdb_candidates ADD COLUMN rating_country TEXT NULL');
        $this->db->query('UPDATE tmdb_candidates SET full_fetched_at = NULL, attempted_at = NULL WHERE full_fetched_at IS NOT NULL');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE tmdb_candidates DROP COLUMN rating_country');
        $this->db->query('ALTER TABLE tmdb_candidates DROP COLUMN content_rating');
    }
}
