<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('high_schools')) {
            return;
        }

        Schema::create('high_schools', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('school_name', 150);
            $table->integer('subdistrict_id');
            $table->decimal('latitude', 10, 8);
            $table->decimal('longitude', 11, 8);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('school_name', 'uk_high_schools_school_name');
            $table->index('subdistrict_id', 'idx_high_schools_subdistrict_id');
            $table->foreign('subdistrict_id', 'fk_high_schools_subdistrict_subdistricts')->references('id')->on('subdistricts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('high_schools');
    }
};
