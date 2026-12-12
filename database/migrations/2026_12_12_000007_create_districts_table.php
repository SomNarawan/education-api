<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'districts';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('district_name', 30);
        $table->integer('province_id');
        $table->unique(['province_id', 'district_name'], 'uk_districts_province_name');
        $table->index('province_id', 'idx_districts_province_id');
        $table->foreign('province_id', 'fk_districts_province_provinces')->references('id')->on('provinces');
    }
};
