<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'sync_types';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('sync_type', 50);
        $table->unique('sync_type', 'uk_sync_types_sync_type');
    }
};
