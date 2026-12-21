<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Catalog\Services\AgeRatings;

/**
 * The minimum age of a movie's or show's content rating (PRO-05), beside the label already
 * stored. Titles already described get theirs from that label at once, without asking TMDB:
 * the label's country was not stored, so it is read with the first table that knows it
 * (AgeRatings::guess). Titles without a label get one at their next lookup.
 */
final class AddAgeRatings extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE titles ADD COLUMN rating_age INTEGER CHECK (rating_age IS NULL OR rating_age BETWEEN 0 AND 18)');

        $labels = $this->db->query(
            "SELECT DISTINCT content_rating FROM titles WHERE kind IN ('movie', 'show') AND content_rating IS NOT NULL",
        )->getResultArray();

        foreach (array_column($labels, 'content_rating') as $label) {
            $age = AgeRatings::guess((string) $label);

            if ($age !== null) {
                $this->db->query(
                    "UPDATE titles SET rating_age = ? WHERE kind IN ('movie', 'show') AND content_rating = ?",
                    [$age, $label],
                );
            }
        }
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE titles DROP COLUMN rating_age');
    }
}
