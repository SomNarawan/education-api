<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'syncs';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->integer('sync_type');
        $table->integer('inserted_count')->default(0);
        $table->integer('updated_count')->default(0);
        $table->integer('inactivated_count')->default(0);
        $table->integer('skipped_count')->default(0);
        $table->enum('status', ['running', 'success', 'partial_success', 'failed']);
        $table->text('error_message')->nullable();
        $table->timestamp('created_at');
        $table->string('created_by', 255);
        $table->timestamp('updated_at')->nullable();
        $table->string('updated_by', 255);
        $table->index(['sync_type', 'status'], 'idx_syncs_sync_type_status');
        $table->foreign('sync_type', 'fk_syncs_sync_type_sync_types')->references('id')->on('sync_types');
    }
};
