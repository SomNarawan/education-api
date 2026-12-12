<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'high_schools';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('school_name', 150);
        $table->integer('subdistrict_id');
        $table->decimal('latitude', 10, 8);
        $table->decimal('longitude', 11, 8);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('school_name', 'uk_high_schools_school_name');
        $table->index('subdistrict_id', 'idx_high_schools_subdistrict_id');
        $table->foreign('subdistrict_id', 'fk_high_schools_subdistrict_subdistricts')->references('id')->on('subdistricts');
    }
};
