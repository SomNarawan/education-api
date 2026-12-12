<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'failed_jobs';

    protected function define(Blueprint $table): void
    {
        $table->id();
        $table->string('uuid');
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
        $table->unique('uuid');
    }
};
