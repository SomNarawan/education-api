<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('students')) {
            return;
        }

        Schema::create('students', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('student_code', 10);
            $table->string('student_id_card', 13)->nullable();
            $table->integer('title_id');
            $table->string('first_name_th', 50);
            $table->string('last_name_th', 50);
            $table->string('first_name_en', 50)->nullable();
            $table->string('last_name_en', 50)->nullable();
            $table->string('phone', 10)->nullable();
            $table->string('email', 50)->nullable();
            $table->string('teacher_id', 50)->nullable();
            $table->string('teacher_full_name', 255)->nullable();
            $table->integer('student_status_id');
            $table->integer('admission_channel_id');
            $table->integer('high_school_id')->nullable();
            $table->integer('curriculum_id');
            $table->string('curriculum_code', 255);
            $table->integer('study_plan_id');
            $table->string('study_plan_name_th', 255);
            $table->boolean('is_international')->default(false);
            $table->integer('system_department_id');
            $table->year('entry_year');
            $table->integer('study_year')->nullable();
            $table->integer('study_semester')->nullable();
            $table->string('study_period', 100)->nullable();
            $table->decimal('gpa', 3, 2)->nullable();
            $table->decimal('gpax', 3, 2)->nullable();
            $table->integer('passed_credits')->nullable();
            $table->integer('not_passed_credits')->nullable();
            $table->integer('overed_credits')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('deleted_at')->nullable();
            $table->integer('guardian_title_id')->nullable();
            $table->string('guardian_first_name_th', 50)->nullable();
            $table->string('guardian_last_name_th', 50)->nullable();
            $table->integer('guardian_relationship_id')->nullable();
            $table->string('guardian_phone', 10)->nullable();

            $table->unique('student_code', 'uk_students_student_code');
            $table->unique('student_id_card', 'uk_students_student_id_card');
            $table->index('admission_channel_id', 'idx_students_admission_channel_id');
            $table->index('high_school_id', 'idx_students_high_school_id');
            $table->index('student_status_id', 'idx_students_student_status_id');
            $table->index('title_id', 'idx_students_title_id');
            $table->index('study_plan_id', 'idx_students_study_plan_id');
            $table->index('teacher_id', 'idx_students_teacher_id');
            $table->index('guardian_title_id', 'idx_students_guardian_title_id');
            $table->index('guardian_relationship_id', 'idx_students_guardian_relationship_id');
            $table->index(['system_department_id', 'entry_year', 'study_year', 'study_semester'], 'idx_students_department_entry_study');

            $table->foreign('admission_channel_id', 'fk_students_admission_channel_admission_channels')->references('id')->on('admission_channels');
            $table->foreign('guardian_relationship_id', 'fk_students_guardian_relationship_relationships')->references('id')->on('relationships');
            $table->foreign('guardian_title_id', 'fk_students_guardian_title_titles')->references('id')->on('titles');
            $table->foreign('high_school_id', 'fk_students_high_school_high_schools')->references('id')->on('high_schools');
            $table->foreign('student_status_id', 'fk_students_student_status_student_statuses')->references('id')->on('student_statuses');
            $table->foreign('system_department_id', 'fk_students_system_department_system_departments')->references('id')->on('system_departments');
            $table->foreign('title_id', 'fk_students_title_titles')->references('id')->on('titles');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};
