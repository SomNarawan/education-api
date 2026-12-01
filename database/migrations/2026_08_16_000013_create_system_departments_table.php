<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_departments')) {
            return;
        }

        Schema::create('system_departments', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('th_name', 255);
            $table->string('en_name', 255);
            $table->string('th_short_name', 50);
            $table->string('en_short_name', 50);
            $table->integer('system_faculty_id');
            $table->timestamp('created_at');
            $table->string('created_by', 255);
            $table->timestamp('updated_at');
            $table->string('updated_by', 255);
            $table->enum('status', ['active', 'inactive'])->nullable()->default('active');
            $table->integer('sync_id');

            $table->unique('th_name', 'uk_system_departments_th_name');
            $table->index('system_faculty_id', 'idx_system_departments_system_faculty_id');
            $table->foreign('system_faculty_id', 'fk_system_departments_system_faculty_system_faculties')->references('id')->on('system_faculties');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_departments');
    }
};
