<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('syncs')) {
            return;
        }

        Schema::create('syncs', function (Blueprint $table) {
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

            $table->index('sync_type', 'idx_syncs_sync_type');
            $table->foreign('sync_type', 'fk_syncs_sync_type_sync_types')->references('id')->on('sync_types');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('syncs');
    }
};
