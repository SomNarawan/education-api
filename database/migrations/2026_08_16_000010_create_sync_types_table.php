<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_types')) {
            return;
        }

        Schema::create('sync_types', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('sync_type', 50);

            $table->unique('sync_type', 'uk_sync_types_sync_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_types');
    }
};
