<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_guardian_phone_histories')) {
            return;
        }

        Schema::create('student_guardian_phone_histories', function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('student_id');
            $table->string('old_phone', 10)->nullable();
            $table->string('new_phone', 10)->nullable();
            $table->string('updated_by', 150);
            $table->timestamp('updated_at');

            $table->foreign('student_id', 'fk_student_guardian_phone_histories_students')->references('id')->on('students');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_guardian_phone_histories');
    }
};
