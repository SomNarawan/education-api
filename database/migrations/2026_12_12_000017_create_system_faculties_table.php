<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'system_faculties';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('th_name', 255);
        $table->string('en_name', 255);
        $table->string('th_short_name', 50);
        $table->string('en_short_name', 50);
        $this->auditColumns($table, 255);
        $table->enum('status', ['active', 'inactive'])->nullable()->default('active');
        $table->integer('sync_id');
        $table->unique('th_name', 'uk_system_faculties_th_name');
        $table->index('sync_id', 'idx_system_faculties_sync_id');
        $table->foreign('sync_id', 'fk_system_faculties_sync_syncs')->references('id')->on('syncs');
    }
};
