<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'provinces';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('province_name', 30);
        $table->unique('province_name', 'uk_provinces_province_name');
    }
};
