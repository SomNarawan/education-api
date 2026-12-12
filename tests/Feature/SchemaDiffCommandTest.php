<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaDiffCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_migrated_database_matches(): void
    {
        $this->artisan('schema:diff')
            ->expectsOutput('The database matches the migrations.')
            ->assertSuccessful();

        $this->assertSame([], array_filter(
            Schema::getTableListing(schemaQualified: false),
            fn (string $table) => str_starts_with($table, 'schema_diff_tmp_'),
        ));
    }

    public function test_it_tells_what_migrate_fixes_from_what_remains(): void
    {
        Schema::table('students', fn (Blueprint $table) => $table->string('nickname', 30)->nullable());
        Schema::table('imports', fn (Blueprint $table) => $table->dropIndex('idx_imports_status'));
        Schema::create('legacy_reports', fn (Blueprint $table) => $table->id());
        Schema::create('users', fn (Blueprint $table) => $table->id());

        $this->artisan('schema:diff')
            ->expectsOutputToContain('column nickname varchar has no migration')
            ->expectsOutputToContain('index idx_imports_status (status) is missing')
            ->expectsOutputToContain('table has no migration')
            ->expectsOutputToContain('unused table, migrate drops it')
            ->expectsOutputToContain('2 difference(s) that migrate fixes.')
            ->expectsOutputToContain('2 difference(s) remain after migrate')
            ->assertFailed();
    }
}
