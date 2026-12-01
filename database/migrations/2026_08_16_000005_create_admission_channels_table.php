<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admission_channels')) {
            return;
        }

        Schema::create('admission_channels', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('channel_name', 100);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('created_at');
            $table->string('created_by', 150);
            $table->timestamp('updated_at');
            $table->string('updated_by', 150);

            $table->unique('channel_name', 'uk_admission_channels_channel_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_channels');
    }
};
