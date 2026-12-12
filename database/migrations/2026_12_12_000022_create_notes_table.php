<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'notes';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->integer('student_id');
        $table->integer('note_type_id');
        $table->string('remark', 255)->nullable();
        $table->timestamp('created_at');
        $table->string('created_by', 255);
        $table->timestamp('deleted_at')->nullable();
        $table->string('deleted_by', 255)->nullable();
        $table->index('note_type_id', 'idx_notes_note_type_id');
        $table->index('student_id', 'idx_notes_student_id');
        $table->foreign('note_type_id', 'fk_notes_note_type_note_types')->references('id')->on('note_types');
        $table->foreign('student_id', 'fk_notes_student_students')->references('id')->on('students');
    }
};
