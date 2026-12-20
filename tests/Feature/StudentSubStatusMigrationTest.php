<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StudentSubStatusMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_trims_an_older_student_statuses_table_and_keeps_its_rows(): void
    {
        DB::table('student_statuses')->insert(['id' => 1, 'status_name' => 'กำลังศึกษา']);
        Schema::table('student_statuses', function (Blueprint $table): void {
            $table->string('status')->default('active');
            $table->string('created_by')->default('system');
        });
        $migration = require database_path('migrations/2026_12_20_000001_add_student_sub_status_and_trim_student_statuses.php');

        $migration->up();
        $migration->up(); // Nothing left to change.

        $this->assertSame(['id', 'status_name'], Schema::getColumnListing('student_statuses'));
        $this->assertDatabaseHas('student_statuses', ['id' => 1, 'status_name' => 'กำลังศึกษา']);
        $this->assertTrue(Schema::hasColumn('students', 'student_sub_status_id'));
    }
}
