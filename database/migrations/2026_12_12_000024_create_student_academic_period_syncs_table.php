<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'student_academic_period_syncs';

    protected function define(Blueprint $table): void
    {
        $table->id();
        $table->date('reference_date');
        $table->boolean('is_international')->default(false);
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
    }
};
