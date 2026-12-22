<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_the_starting_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(
            [
                'provinces' => 77, 'districts' => 928, 'subdistricts' => 7436, 'sync_types' => 4,
                'import_types' => 2, 'titles' => 7, 'admission_channels' => 4, 'note_types' => 12,
                'relationships' => 20, 'student_statuses' => 3, 'student_sub_statuses' => 2, 'high_schools' => 592,
            ],
            $this->counts(),
        );
        $this->assertSame(
            ['กำลังศึกษา', 'จบการศึกษา', 'พ้นสภาพนิสิต'],
            DB::table('student_statuses')->orderBy('id')->pluck('status_name')->all(),
        );
        $this->assertSame(['student', 'grade'], DB::table('import_types')->orderBy('id')->pluck('type')->all());
    }

    public function test_running_again_keeps_admin_changes_and_restores_reference_data(): void
    {
        $this->seed(DatabaseSeeder::class);
        DB::table('titles')->where('id', 1)->update(['title_name_en' => 'Mr', 'status' => 'inactive']);
        DB::table('relationships')->insert([
            'id' => 21, 'relationship_name' => 'เพื่อน', 'status' => 'active',
            'created_at' => now(), 'created_by' => 'admin', 'updated_at' => now(), 'updated_by' => 'admin',
        ]);
        DB::table('relationships')->where('id', 20)->delete();
        DB::table('high_schools')->where('id', 592)->delete();
        DB::table('provinces')->where('id', 1)->update(['province_name' => 'แก้ผิด']);
        $before = $this->counts();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($before, $this->counts());
        $this->assertSame('Mr', DB::table('titles')->where('id', 1)->value('title_name_en'));
        $this->assertSame('inactive', DB::table('titles')->where('id', 1)->value('status'));
        $this->assertSame('เพื่อน', DB::table('relationships')->where('id', 21)->value('relationship_name'));
        $this->assertSame('กรุงเทพมหานคร', DB::table('provinces')->where('id', 1)->value('province_name'));
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];

        foreach ([
            'provinces', 'districts', 'subdistricts', 'sync_types', 'import_types',
            'titles', 'admission_channels', 'note_types', 'relationships', 'student_statuses', 'student_sub_statuses',
            'high_schools',
        ] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
