<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'note_types';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('note', 255);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('note', 'uk_note_types_note');
    }
};
