<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'student_guardian_phone_histories';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->integer('student_id');
        $table->string('old_phone', 10)->nullable();
        $table->string('new_phone', 10)->nullable();
        $table->string('updated_by', 150);
        $table->timestamp('updated_at');
        $table->index(['student_id', 'updated_at'], 'idx_student_guardian_phone_histories_student_updated');
        $table->foreign('student_id', 'fk_student_guardian_phone_histories_students')->references('id')->on('students');
    }
};
