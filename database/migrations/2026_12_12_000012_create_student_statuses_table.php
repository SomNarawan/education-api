<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'student_statuses';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('status_name', 50);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('status_name', 'uk_student_statuses_status_name');
    }
};
