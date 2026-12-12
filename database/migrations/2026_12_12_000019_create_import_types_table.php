<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'import_types';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('type', 50);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $table->timestamp('created_at')->useCurrent();
        $table->string('created_by', 150);
        $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        $table->string('updated_by', 150);
        $table->unique('type', 'uk_import_types_type');
    }
};
