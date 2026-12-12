<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'subdistricts';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('subdistrict_name', 30);
        $table->char('postal_code', 5);
        $table->integer('district_id');
        $table->unique(['district_id', 'subdistrict_name'], 'uk_subdistricts_district_name');
        $table->index('district_id', 'idx_subdistricts_district_id');
        $table->foreign('district_id', 'fk_subdistricts_district_districts')->references('id')->on('districts');
    }
};
