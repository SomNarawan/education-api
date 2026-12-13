<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'imports';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->integer('import_type_id');
        $table->integer('system_department_id')->nullable();
        $table->integer('curriculum_id');
        $table->string('curriculum_code', 255);
        $table->integer('curriculum_plan_id')->nullable();
        $table->string('curriculum_plan_name_th', 255)->nullable();
        $table->string('file_name', 255);
        $table->string('file_result_path', 500)->nullable();
        $table->integer('total_count')->default(0);
        $table->integer('success_count')->default(0);
        $table->integer('failed_count')->default(0);
        $table->enum('status', ['queued', 'processing', 'completed', 'completed_with_errors', 'failed'])->default('processing');
        $table->text('error_message')->nullable();
        $table->string('imported_by', 150);
        $table->timestamp('started_at')->useCurrent();
        $table->timestamp('completed_at')->nullable();
        $table->index(['import_type_id', 'started_at'], 'idx_imports_import_type_started_at');
        $table->index('status', 'idx_imports_status');
        $table->index('imported_by', 'idx_imports_imported_by');
        $table->index('system_department_id', 'idx_imports_system_department_id');
        $table->foreign('import_type_id', 'fk_imports_import_type_import_types')->references('id')->on('import_types');
        $table->foreign('system_department_id', 'fk_imports_system_department_system_departments')->references('id')->on('system_departments');
    }
};
