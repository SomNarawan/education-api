<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'cache';

    protected function define(Blueprint $table): void
    {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
        $table->index('expiration');
    }
};
