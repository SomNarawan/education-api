<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('imports')) {
            return;
        }

        Schema::create('imports', function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('import_type_id');
            $table->integer('curriculum_id');
            $table->string('curriculum_code', 255);
            $table->integer('curriculum_plan_id')->nullable();
            $table->string('curriculum_plan_name_th', 255)->nullable();
            $table->string('file_name', 255);
            $table->string('file_result_path', 500)->nullable();
            $table->integer('total_count')->default(0);
            $table->integer('success_count')->default(0);
            $table->integer('failed_count')->default(0);
            $table->enum('status', ['processing', 'completed', 'completed_with_errors', 'failed'])->default('processing');
            $table->text('error_message')->nullable();
            $table->string('imported_by', 150);
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();

            $table->index('import_type_id', 'idx_imports_import_type_id');
            $table->index('status', 'idx_imports_status');
            $table->index('imported_by', 'idx_imports_imported_by');
            $table->foreign('import_type_id', 'fk_imports_import_type_import_types')->references('id')->on('import_types');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imports');
    }
};
