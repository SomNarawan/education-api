<?php

use App\Database\TableMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends TableMigration
{
    protected string $table = 'auth_sessions';

    protected function define(Blueprint $table): void
    {
        $table->uuid('id')->primary();
        $table->string('nontri_id');
        $table->json('roles');
        // Encrypted with APP_KEY (AuthSession casts).
        $table->text('intranet_token');
        $table->text('sso_token')->nullable();
        // dateTime, not timestamp: with explicit_defaults_for_timestamp=OFF MySQL
        // gives NOT NULL timestamps implicit defaults (ON UPDATE CURRENT_TIMESTAMP
        // on the first, '0000-00-00' on the rest), which breaks strict mode.
        $table->dateTime('expires_at');
        $table->dateTime('checked_at');
        $table->timestamp('revoked_at')->nullable();
        $table->string('revoke_reason', 50)->nullable();
        $table->timestamps();
        $table->index('nontri_id');
        $table->index('expires_at');
    }
};
