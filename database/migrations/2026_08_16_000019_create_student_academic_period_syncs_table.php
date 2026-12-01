<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_academic_period_syncs')) {
            return;
        }

        Schema::create('student_academic_period_syncs', function (Blueprint $table) {
            $table->id();
            $table->date('reference_date');
            $table->unsignedSmallInteger('academic_year')->nullable();
            $table->string('term_code', 20)->nullable();
            $table->string('term_name_th', 100)->nullable();
            $table->unsignedInteger('total_students')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('status', 20);
            $table->text('error_message')->nullable();
            $table->string('created_by', 255);
            $table->string('updated_by', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_academic_period_syncs');
    }
};
