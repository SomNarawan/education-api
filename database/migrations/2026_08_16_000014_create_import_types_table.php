<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('import_types')) {
            return;
        }

        Schema::create('import_types', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('type', 50);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at')->useCurrent();
            $table->string('created_by', 150);
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->string('updated_by', 150);

            $table->unique('type', 'uk_import_types_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_types');
    }
};
