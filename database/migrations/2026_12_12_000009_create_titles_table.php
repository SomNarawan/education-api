<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'titles';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('title_abbr_th', 50);
        $table->string('title_abbr_en', 50);
        $table->string('title_name_th', 50);
        $table->string('title_name_en', 50);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('title_abbr_th', 'uk_titles_title_abbr_th');
        $table->unique('title_abbr_en', 'uk_titles_title_abbr_en');
        $table->unique('title_name_th', 'uk_titles_title_name_th');
        $table->unique('title_name_en', 'uk_titles_title_name_en');
    }
};
