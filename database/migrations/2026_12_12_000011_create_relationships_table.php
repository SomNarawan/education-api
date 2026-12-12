<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'relationships';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('relationship_name', 50);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('relationship_name', 'uk_relationships_relationship_name');
    }
};
