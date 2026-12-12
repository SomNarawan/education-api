<?php

use App\Database\DropsUnusedSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Removes what older databases still have but nothing uses: the Laravel
 * starter tables for password users, Sanctum tokens and sessions (sign-in
 * uses the portal or mock login with our own JWT and auth_sessions, and
 * every route is a stateless API route), and a second index on
 * students.teacher_id. Nothing is restored on rollback.
 */
return new class extends Migration implements DropsUnusedSchema
{
    public function droppedTables(): array
    {
        return ['users', 'password_reset_tokens', 'personal_access_tokens', 'sessions'];
    }

    public function droppedIndexes(): array
    {
        return ['students' => ['idx_student_teacher_id']];
    }

    public function up(): void
    {
        foreach ($this->droppedIndexes() as $table => $indexes) {
            foreach ($indexes as $index) {
                if (Schema::hasIndex($table, $index)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
                }
            }
        }

        foreach ($this->droppedTables() as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void {}
};
