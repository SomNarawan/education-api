<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('titles')) {
            return;
        }

        Schema::create('titles', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('title_abbr_th', 50);
            $table->string('title_abbr_en', 50);
            $table->string('title_name_th', 50);
            $table->string('title_name_en', 50);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('title_abbr_th', 'uk_titles_title_abbr_th');
            $table->unique('title_abbr_en', 'uk_titles_title_abbr_en');
            $table->unique('title_name_th', 'uk_titles_title_name_th');
            $table->unique('title_name_en', 'uk_titles_title_name_en');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('titles');
    }
};
