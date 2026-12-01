<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_statuses')) {
            return;
        }

        Schema::create('student_statuses', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('status_name', 50);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('status_name', 'uk_student_statuses_status_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_statuses');
    }
};
