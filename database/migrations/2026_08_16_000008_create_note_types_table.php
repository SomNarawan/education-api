<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('note_types')) {
            return;
        }

        Schema::create('note_types', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('note', 255);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('note', 'uk_note_types_note');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('note_types');
    }
};
