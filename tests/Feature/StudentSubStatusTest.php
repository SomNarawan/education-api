<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Services\Auth\JwtIssuer;
use App\Services\ListOfValues\ListOfValueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class StudentSubStatusTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private int $retired;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);
        $this->seedMasterData();
        $this->retired = DB::table('student_statuses')->where('status_name', Status::RETIRED)->value('id');
        $this->insertStudent(['id' => 1, 'student_status_id' => $this->retired]);
        $this->withToken(app(JwtIssuer::class)->issue([
            'role' => ['admin'], 'current_role' => 'admin', 'nontri_id' => 'admin',
            'iat' => time(), 'exp' => time() + 3600,
        ]));
    }

    public function test_the_main_statuses_are_read_only(): void
    {
        $this->getJson('/api/student-statuses')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson("/api/student-statuses/{$this->retired}")->assertOk()
            ->assertJsonPath('data', ['id' => $this->retired, 'status_name' => Status::RETIRED]);

        $this->postJson('/api/student-statuses', ['status_name' => 'ใหม่'])->assertMethodNotAllowed();
        $this->putJson("/api/student-statuses/{$this->retired}", ['status_name' => 'ใหม่'])->assertMethodNotAllowed();
        $this->patchJson("/api/student-statuses/{$this->retired}/status", ['status' => 'inactive'])->assertNotFound();

        $this->assertDatabaseHas('student_statuses', ['id' => $this->retired, 'status_name' => Status::RETIRED]);
        $this->assertDatabaseCount('student_statuses', 3);
    }

    public function test_sub_statuses_are_managed_under_a_main_status(): void
    {
        $this->getJson('/api/student-sub-statuses')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.student_status_name', Status::RETIRED);

        $this->postJson('/api/student-sub-statuses', ['sub_status_name' => 'ไม่มีสถานะหลัก'])->assertUnprocessable();
        $this->postJson('/api/student-sub-statuses', ['student_status_id' => $this->retired, 'sub_status_name' => 'ลาออก'])
            ->assertUnprocessable();
        $this->postJson('/api/student-sub-statuses', ['student_status_id' => 1, 'sub_status_name' => 'ลาออก'])->assertCreated();

        $this->putJson("/api/student-sub-statuses/{$this->subId('คัดชื่อออก')}", ['sub_status_name' => 'ลาออก'])->assertUnprocessable();
        $this->putJson("/api/student-sub-statuses/{$this->subId('คัดชื่อออก')}", ['sub_status_name' => 'ถูกคัดชื่อออก', 'student_status_id' => 1])
            ->assertOk()
            ->assertJsonPath('data.student_status_id', $this->retired);
    }

    public function test_a_refused_sub_status_names_its_fields_in_thai(): void
    {
        $this->postJson('/api/student-sub-statuses', [])
            ->assertJsonValidationErrors([
                'student_status_id' => 'กรุณาระบุข้อมูล สถานภาพนิสิต',
                'sub_status_name' => 'กรุณาระบุข้อมูล ชื่อสถานะย่อย',
            ]);
        $this->postJson('/api/student-sub-statuses', ['student_status_id' => $this->retired, 'sub_status_name' => 'ลาออก'])
            ->assertJsonValidationErrors(['sub_status_name' => 'ชื่อสถานะย่อย นี้มีอยู่ในระบบแล้ว']);

        // Keeping its own name is not a duplicate, and a missing record is 404 first.
        $this->putJson("/api/student-sub-statuses/{$this->subId('ลาออก')}", ['sub_status_name' => 'ลาออก'])->assertOk();
        $this->putJson('/api/student-sub-statuses/999', [])->assertNotFound();
    }

    public function test_the_form_options_have_the_active_sub_statuses(): void
    {
        $this->patchJson("/api/student-sub-statuses/{$this->subId('ลาออก')}/status", ['status' => 'inactive'])->assertOk();

        $options = app(ListOfValueService::class)->studentSubStatusOptions()->all();

        $this->assertSame(['คัดชื่อออก'], array_column($options, 'name_th'));
        $this->assertSame([$this->retired], array_column($options, 'student_status_id'));
    }

    public function test_a_student_keeps_a_sub_status_until_the_status_changes(): void
    {
        $resigned = $this->subId('ลาออก');
        $this->save(['student_sub_status_id' => $resigned])->assertOk();
        $this->getJson('/api/students/1')->assertJsonPath('data.student_sub_status_name', 'ลาออก');

        $this->save(['first_name_th' => 'ใหม่'])->assertOk();
        $this->assertDatabaseHas('students', ['id' => 1, 'student_sub_status_id' => $resigned]);

        $graduated = DB::table('student_statuses')->where('status_name', Status::GRADUATED)->value('id');
        $this->save(['student_status_id' => $graduated])->assertOk();
        $this->assertDatabaseHas('students', ['id' => 1, 'student_sub_status_id' => null]);

        $this->save(['student_status_id' => $this->retired, 'student_sub_status_id' => $resigned])->assertOk();
        $this->assertDatabaseHas('students', ['id' => 1, 'student_sub_status_id' => $resigned]);
    }

    public function test_a_sub_status_must_be_under_the_students_status(): void
    {
        $this->save(['student_status_id' => 1, 'student_sub_status_id' => $this->subId('ลาออก')])
            ->assertJsonValidationErrors('student_sub_status_id');
    }

    private function save(array $fields): TestResponse
    {
        return $this->patchJson('/api/students/1', $fields);
    }

    private function subId(string $name): int
    {
        return (int) DB::table('student_sub_statuses')
            ->where('student_status_id', $this->retired)->where('sub_status_name', $name)->value('id');
    }
}
