<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'admission_channels';

    protected function define(Blueprint $table): void
    {
        $table->integer('id', true);
        $table->string('channel_name', 100);
        $table->enum('status', ['active', 'inactive'])->default('active');
        $this->auditColumns($table);
        $table->unique('channel_name', 'uk_admission_channels_channel_name');
    }
};
