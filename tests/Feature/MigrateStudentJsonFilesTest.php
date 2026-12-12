<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class MigrateStudentJsonFilesTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seedMasterData();
        $this->insertStudent(['id' => 1, 'student_code' => '6500000001']);
        $this->insertStudent(['id' => 2, 'student_code' => '6500000002']);
    }

    public function test_renames_code_files_to_id_files(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data/grade_attempts/6500000001.json', '{"grade_attempts":[]}');
        $disk->put('data/enrollments/6500000001.json', '[1]');
        $disk->put('data/graph/by_group/6500000001_1.json', '[]');
        $disk->put('data/graph/by_group/6500000001_2.json', '[]');

        $this->artisan('students:migrate-json-files')->assertSuccessful();

        $disk->assertExists('data/grade_attempts/1.json');
        $disk->assertExists('data/graph/by_group/1_1.json');
        $disk->assertExists('data/graph/by_group/1_2.json');
        $this->assertSame('[1]', $disk->get('data/enrollments/1.json'));
        $disk->assertMissing('data/enrollments/6500000001.json');
        $disk->assertMissing('data/graph/by_group/6500000001_1.json');
    }

    public function test_dry_run_changes_nothing(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data/enrollments/6500000001.json', '[]');
        $disk->put('data/enrollments/6599999999.json', '[]');

        $this->artisan('students:migrate-json-files', ['--dry-run' => true, '--prune-orphans' => true])
            ->expectsOutputToContain('1 renamed, 0 conflicts, 1 orphans')
            ->assertSuccessful();

        $disk->assertExists('data/enrollments/6500000001.json');
        $disk->assertExists('data/enrollments/6599999999.json');
        $disk->assertMissing('data/enrollments/1.json');
    }

    public function test_running_twice_leaves_id_files_alone(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data/enrollments/6500000001.json', '[]');

        $this->artisan('students:migrate-json-files')->assertSuccessful();
        $this->artisan('students:migrate-json-files')
            ->expectsOutputToContain('0 renamed, 0 conflicts, 0 orphans')
            ->assertSuccessful();

        $disk->assertExists('data/enrollments/1.json');
    }

    public function test_an_existing_id_file_is_not_overwritten(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data/enrollments/6500000001.json', '["old"]');
        $disk->put('data/enrollments/1.json', '["new"]');

        $this->artisan('students:migrate-json-files')->assertFailed();

        $this->assertSame('["new"]', $disk->get('data/enrollments/1.json'));
        $disk->assertExists('data/enrollments/6500000001.json');
    }

    public function test_orphans_are_listed_and_only_deleted_when_asked(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data/grade_attempts/6599999999.json', '[]');
        $disk->put('data/graph/by_group/6599999999_1.json', '[]');

        $this->artisan('students:migrate-json-files')->assertSuccessful();
        $disk->assertExists('data/grade_attempts/6599999999.json');

        $this->artisan('students:migrate-json-files', ['--prune-orphans' => true])->assertSuccessful();
        $disk->assertMissing('data/grade_attempts/6599999999.json');
        $disk->assertMissing('data/graph/by_group/6599999999_1.json');
    }

    public function test_soft_deleted_students_keep_their_files(): void
    {
        DB::table('students')->where('id', 2)->update(['deleted_at' => now()]);
        $disk = Storage::disk('local');
        $disk->put('data/enrollments/6500000002.json', '[]');

        $this->artisan('students:migrate-json-files', ['--prune-orphans' => true])->assertSuccessful();

        $disk->assertExists('data/enrollments/2.json');
    }
}
