<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two fixes to databases built from the original SQL dump; a database
     * built by the migrations already has neither problem.
     *
     * - students had two identical indexes on teacher_id.
     * - notes.student_id had no foreign key, so a note could point to a
     *   student that does not exist.
     */
    public function up(): void
    {
        if (Schema::hasIndex('students', 'idx_student_teacher_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->dropIndex('idx_student_teacher_id');
            });
        }

        if (! $this->notesReferenceStudents()) {
            $orphans = DB::table('notes')
                ->whereNotIn('student_id', DB::table('students')->select('id'))
                ->count();

            if ($orphans > 0) {
                throw new RuntimeException(
                    "{$orphans} notes point to students that do not exist. Fix or delete them before migrating."
                );
            }

            Schema::table('notes', function (Blueprint $table) {
                $table->foreign('student_id', 'fk_notes_student_students')->references('id')->on('students');
            });
        }
    }

    /**
     * Nothing to undo: the duplicate index served no purpose, and the key is
     * part of the notes table from its own migration on new databases.
     */
    public function down(): void {}

    private function notesReferenceStudents(): bool
    {
        return collect(Schema::getForeignKeys('notes'))->contains(
            fn (array $key) => $key['columns'] === ['student_id'] && $key['foreign_table'] === 'students',
        );
    }
};
