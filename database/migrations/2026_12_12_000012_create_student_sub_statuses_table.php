<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'student_sub_statuses';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->integer('student_status_id');
        $table->string('sub_status_name', 50);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique(['student_status_id', 'sub_status_name'], 'uk_student_sub_statuses_status_name');
        $table->foreign('student_status_id', 'fk_student_sub_statuses_student_statuses')->references('id')->on('student_statuses');
    }
};
