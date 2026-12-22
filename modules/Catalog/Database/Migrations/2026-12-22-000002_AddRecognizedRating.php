<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The content rating an NFO file gives a movie or show and its minimum age (REC-08, PRO-05), kept
 * apart from the ones shown so that they return when what a source said is discarded.
 */
final class AddRecognizedRating extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE titles ADD COLUMN recognized_rating TEXT');
        $this->db->query('ALTER TABLE titles ADD COLUMN recognized_rating_age INTEGER CHECK (recognized_rating_age IS NULL OR recognized_rating_age BETWEEN 0 AND 18)');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE titles DROP COLUMN recognized_rating_age');
        $this->db->query('ALTER TABLE titles DROP COLUMN recognized_rating');
    }
}
