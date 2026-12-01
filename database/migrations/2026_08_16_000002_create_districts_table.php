<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('districts')) {
            return;
        }

        Schema::create('districts', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('district_name', 30);
            $table->integer('province_id');

            $table->unique(['province_id', 'district_name'], 'uk_districts_province_name');
            $table->index('province_id', 'idx_districts_province_id');
            $table->foreign('province_id', 'fk_districts_province_provinces')->references('id')->on('provinces');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('districts');
    }
};
