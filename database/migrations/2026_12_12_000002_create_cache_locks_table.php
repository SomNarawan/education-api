<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'cache_locks';

    protected function define(Blueprint $table): void
    {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
        $table->index('expiration');
    }
};
