<?php

namespace Tests\Feature;

use Database\Seeders\MasterDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RenameAdmissionChannelsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_renames_old_names_and_keeps_names_an_admin_changed(): void
    {
        $this->seed(MasterDataSeeder::class);
        $seeded = $this->names();
        $migration = require database_path('migrations/2026_12_17_000001_rename_admission_channels.php');

        $migration->down();
        $this->assertSame([1 => 'Portfolio', 2 => 'โควตา', 3 => 'รับตรงร่วมกัน', 4 => 'Admission'], $this->names());

        $migration->up();
        $this->assertSame($seeded, $this->names());

        $migration->down();
        DB::table('admission_channels')->where('id', 2)->update(['channel_name' => 'โควตาพิเศษ']);
        $migration->up();
        $this->assertSame(array_replace($seeded, [2 => 'โควตาพิเศษ']), $this->names());
    }

    /**
     * @return array<int, string>
     */
    private function names(): array
    {
        return DB::table('admission_channels')->orderBy('id')->pluck('channel_name', 'id')->all();
    }
}
