<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Brings a database whose baseline migrations ran earlier up to date: an
 * import records its department (imports.system_department_id) and an academic
 * period sync records whether it was international
 * (student_academic_period_syncs.is_international). Does nothing on a new
 * database, where the create_* files already define both tables this way.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Each adds only what the existing table lacks.
        (require __DIR__.'/2026_12_12_000020_create_imports_table.php')->up();
        (require __DIR__.'/2026_12_12_000024_create_student_academic_period_syncs_table.php')->up();
    }

    /** The create_* files define the tables with these columns too. */
    public function down(): void {}
};
