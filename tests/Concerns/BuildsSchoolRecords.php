<?php

namespace Tests\Concerns;

use App\Models\Sync;
use Database\Seeders\MasterDataSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Rows for tests on the real schema (RefreshDatabase runs the migrations).
 * Fills the NOT NULL columns a test does not care about.
 */
trait BuildsSchoolRecords
{
    /**
     * Titles, statuses, admission channels... as a new database has them.
     */
    protected function seedMasterData(): void
    {
        $this->seed(MasterDataSeeder::class);
    }

    protected function insertFaculty(int $id, array $attributes = []): void
    {
        DB::table('system_faculties')->insert([
            'id' => $id,
            'th_name' => "คณะ {$id}",
            'en_name' => "Faculty {$id}",
            'th_short_name' => "ค{$id}",
            'en_short_name' => "F{$id}",
            'status' => 'active',
            'sync_id' => $this->fixtureSyncId(Sync::TYPE_SYSTEM_FACULTY),
            ...$this->auditColumns(),
            ...$attributes,
        ]);
    }

    /**
     * Creates the faculty too when it does not exist yet.
     */
    protected function insertDepartment(int $id, int $facultyId = 1, array $attributes = []): void
    {
        if (! DB::table('system_faculties')->where('id', $facultyId)->exists()) {
            $this->insertFaculty($facultyId);
        }

        DB::table('system_departments')->insert([
            'id' => $id,
            'th_name' => "ภาควิชา {$id}",
            'en_name' => "Department {$id}",
            'th_short_name' => "ภ{$id}",
            'en_short_name' => "D{$id}",
            'system_faculty_id' => $facultyId,
            'status' => 'active',
            'sync_id' => $this->fixtureSyncId(Sync::TYPE_SYSTEM_DEPARTMENT),
            ...$this->auditColumns(),
            ...$attributes,
        ]);
    }

    /**
     * Needs the master data seeded. Without a system_department_id the
     * student goes to department 1 of faculty 1, created if missing; a
     * department the test names must exist.
     *
     * @return int the student id
     */
    protected function insertStudent(array $attributes = []): int
    {
        if (! isset($attributes['system_department_id'])) {
            $attributes['system_department_id'] = 1;

            if (! DB::table('system_departments')->where('id', 1)->exists()) {
                $this->insertDepartment(1);
            }
        }

        return DB::table('students')->insertGetId([
            'student_code' => '6500000001',
            'title_id' => 1,
            'first_name_th' => 'ทดสอบ',
            'last_name_th' => 'ระบบ',
            'student_status_id' => 1,
            'admission_channel_id' => 1,
            'curriculum_id' => 4,
            'curriculum_code' => 'CUR-4',
            'study_plan_id' => 3,
            'study_plan_name_th' => 'แผนปกติ',
            'is_international' => false,
            'entry_year' => 2022,
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
    }

    /**
     * One sync row per type for the faculties and departments a test inserts
     * (sync_id is a foreign key to syncs), with its sync type if missing.
     */
    protected function fixtureSyncId(int $syncType): int
    {
        DB::table('sync_types')->insertOrIgnore(['id' => $syncType, 'sync_type' => "sync type {$syncType}"]);

        $existing = DB::table('syncs')->where('sync_type', $syncType)->where('created_by', 'test')->value('id');

        return (int) ($existing ?? DB::table('syncs')->insertGetId([
            'sync_type' => $syncType,
            'status' => 'success',
            ...$this->auditColumns(),
        ]));
    }

    protected function auditColumns(): array
    {
        return [
            'created_at' => now(),
            'created_by' => 'test',
            'updated_at' => now(),
            'updated_by' => 'test',
        ];
    }
}
