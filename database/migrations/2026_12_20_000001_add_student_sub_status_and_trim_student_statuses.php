<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Brings a database whose baseline migrations ran before 2026-12-20 up to
 * date: students get a sub status, and student_statuses, now a fixed list,
 * loses its status and audit columns. Does nothing on a new database, where
 * the create_* files already define both tables this way.
 */
return new class extends Migration
{
    private const UNUSED_COLUMNS = ['status', 'created_at', 'created_by', 'updated_at', 'updated_by'];

    public function up(): void
    {
        // Adds only what the existing table lacks.
        (require __DIR__.'/2026_12_12_000021_create_students_table.php')->up();

        $unused = array_intersect(self::UNUSED_COLUMNS, Schema::getColumnListing('student_statuses'));

        if ($unused !== []) {
            Schema::dropColumns('student_statuses', array_values($unused));
        }
    }

    /** The create_* files define the tables without these columns too. */
    public function down(): void {}
};
