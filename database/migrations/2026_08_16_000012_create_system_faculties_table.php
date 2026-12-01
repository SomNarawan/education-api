<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_faculties')) {
            return;
        }

        Schema::create('system_faculties', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('th_name', 255);
            $table->string('en_name', 255);
            $table->string('th_short_name', 50);
            $table->string('en_short_name', 50);
            $table->timestamp('created_at');
            $table->string('created_by', 255);
            $table->timestamp('updated_at');
            $table->string('updated_by', 255);
            $table->enum('status', ['active', 'inactive'])->nullable()->default('active');
            $table->integer('sync_id');

            $table->unique('th_name', 'uk_system_faculties_th_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_faculties');
    }
};
