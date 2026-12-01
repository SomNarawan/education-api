<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('relationships')) {
            return;
        }

        Schema::create('relationships', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('relationship_name', 50);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('relationship_name', 'uk_relationships_relationship_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relationships');
    }
};
