<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subdistricts')) {
            return;
        }

        Schema::create('subdistricts', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('subdistrict_name', 30);
            $table->char('postal_code', 5);
            $table->integer('district_id');

            $table->unique(['district_id', 'subdistrict_name'], 'uk_subdistricts_district_name');
            $table->index('district_id', 'idx_subdistricts_district_id');
            $table->foreign('district_id', 'fk_subdistricts_district_districts')->references('id')->on('districts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subdistricts');
    }
};
