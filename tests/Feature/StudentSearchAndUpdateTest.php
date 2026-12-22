<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use App\Services\StudyPlans\StudentStudyPlanStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class StudentSearchAndUpdateTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
        ]);

        $this->travelTo('2026-12-01 10:00:00');
        Storage::fake('local');
        Storage::disk('local')->put('data/academic_calendars/2026.json', json_encode([
            'academicYear' => 2026,
            'terms' => [
                ['code' => 'first', 'nameTh' => 'ภาคต้น', 'curriculum' => 'thai', 'startDate' => '2026-06-22', 'endDate' => '2026-11-02'],
                ['code' => 'second', 'nameTh' => 'ภาคปลาย', 'curriculum' => 'thai', 'startDate' => '2026-11-03', 'endDate' => '2027-03-30'],
            ],
        ]));
        $this->seedMasterData();
        $this->insertStudent([
            'id' => 1, 'student_code' => '6500000001', 'student_id_card' => '1100000000001',
            'first_name_th' => 'สมชาย', 'last_name_th' => 'ใจดี', 'phone' => '0812345678',
        ]);
        $this->insertStudent([
            'id' => 2, 'student_code' => '6500000002',
            'first_name_th' => 'สมชาย', 'last_name_th' => 'มีสุข',
        ]);
        $this->insertStudent([
            'id' => 3, 'student_code' => '6500000003', 'title_id' => DB::table('titles')->where('title_abbr_th', 'น.ส.')->value('id'),
            'first_name_th' => 'วิภา', 'last_name_th' => 'ทองแท้',
        ]);
        $this->insertStudent([
            'id' => 4, 'student_code' => '6500000004', 'title_id' => DB::table('titles')->where('title_abbr_th', 'นาง')->value('id'),
            'first_name_th' => 'วิภา', 'last_name_th' => 'ทองแท้',
        ]);

        $this->withToken(app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]));
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function searches(): array
    {
        return [
            'full name' => ['สมชาย ใจดี', [1]],
            'full name with extra spaces' => ['  สมชาย   ใจดี ', [1]],
            'part of each name' => ['สม สุข', [2]],
            'first name' => ['สมชาย', [1, 2]],
            'last name' => ['ใจดี', [1]],
            'student code' => ['0000002', [2]],
            'id card' => ['1100000000001', [1]],
            'name as listed, with the title' => ['น.ส.วิภา ทองแท้', [3]],
            'title apart from the name' => ['น.ส. วิภา ทองแท้', [3]],
            'title in full' => ['นางสาววิภา', [3]],
            'title that starts another title' => ['นางวิภา', [4]],
            'title only' => ['น.ส.', []],
            'title of someone else' => ['น.ส.สมชาย', []],
            'names of two students' => ['ใจดี มีสุข', []],
            'percent sign is literal' => ['%', []],
            'underscore is literal' => ['_', []],
        ];
    }

    /**
     * @param  list<int>  $expectedIds
     */
    #[DataProvider('searches')]
    public function test_text_search(string $text, array $expectedIds): void
    {
        $response = $this->getJson('/api/students?'.http_build_query(['search_text' => $text]))->assertOk();

        $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
    }

    public function test_update_refuses_a_phone_that_is_not_a_number(): void
    {
        $this->patchJson('/api/students/1', ['phone' => 'abc', 'guardian_phone' => '9999999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'guardian_phone']);

        $this->assertSame('0812345678', DB::table('students')->where('id', 1)->value('phone'));
    }

    public function test_update_accepts_mobile_landline_and_empty_phones(): void
    {
        foreach (['0899999999', '021234567', null] as $phone) {
            $this->patchJson('/api/students/1', ['phone' => $phone])->assertOk();
            $this->assertSame($phone, DB::table('students')->where('id', 1)->value('phone'));
        }
    }

    public function test_creating_with_a_deleted_students_code_says_they_can_be_restored(): void
    {
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students', ['student_code' => '6500000001', 'student_id_card' => '1100000000001'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STUDENT_DELETED')
            ->assertJsonPath('errors.student_code.0', 'รหัสนิสิต 6500000001 เป็นของ สมชาย ใจดี ซึ่งถูกลบไปแล้ว')
            ->assertJsonPath('errors.student_id_card.0', 'เลขประจำตัวประชาชนนี้เป็นของ สมชาย ใจดี รหัสนิสิต 6500000001 ซึ่งถูกลบไปแล้ว');
    }

    public function test_creating_with_the_code_of_a_listed_student_is_a_plain_duplicate(): void
    {
        $this->postJson('/api/students', ['student_code' => '6500000001'])
            ->assertUnprocessable()
            ->assertJsonMissingPath('code')
            ->assertJsonPath('errors.student_code.0', 'รหัสนิสิตนี้มีอยู่ในระบบแล้ว');
    }

    public function test_updating_to_a_deleted_students_code_names_them(): void
    {
        $this->deleteJson('/api/students/1')->assertOk();

        $this->patchJson('/api/students/2', ['student_code' => '6500000001', 'student_id_card' => '1100000000001'])
            ->assertUnprocessable()
            ->assertJsonMissingPath('code')
            ->assertJsonPath('errors.student_code.0', 'รหัสนิสิต 6500000001 เป็นของ สมชาย ใจดี ซึ่งถูกลบไปแล้ว')
            ->assertJsonPath('errors.student_id_card.0', 'เลขประจำตัวประชาชนนี้เป็นของ สมชาย ใจดี รหัสนิสิต 6500000001 ซึ่งถูกลบไปแล้ว');
    }

    public function test_a_student_updates_only_their_phones(): void
    {
        $this->actAsStudent('6500000002');

        $this->patchJson('/api/students/2', ['phone' => '0899999999', 'guardian_phone' => '021234567'])->assertOk();

        $this->assertDatabaseHas('students', ['id' => 2, 'phone' => '0899999999', 'guardian_phone' => '021234567']);
    }

    public function test_a_student_cannot_update_any_other_field(): void
    {
        $this->deleteJson('/api/students/1')->assertOk();
        $before = (array) DB::table('students')->find(2);
        $this->actAsStudent('6500000002');

        $fields = [
            'student_code' => '6500000001', 'student_id_card' => '1100000000001', 'title_id' => 1,
            'first_name_th' => 'แก้', 'last_name_th' => 'แก้', 'first_name_en' => null, 'last_name_en' => '',
            'email' => 'a@example.com', 'teacher_id' => 't', 'teacher_full_name' => 'ครู',
            'student_status_id' => 2, 'student_sub_status_id' => 1,
            'admission_channel_id' => 1, 'high_school_id' => null,
            'curriculum_id' => 1, 'curriculum_code' => 'x', 'study_plan_id' => 1, 'study_plan_name_th' => 'x',
            'is_international' => true, 'system_department_id' => 1, 'entry_year' => 2024,
            'guardian_title_id' => 1, 'guardian_first_name_th' => 'แก้', 'guardian_last_name_th' => 'แก้',
            'guardian_relationship_id' => 1,
        ];

        // Sent with a valid phone: nothing is saved, not even the phone.
        $this->patchJson('/api/students/2', ['phone' => '0899999999', ...$fields])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(array_keys($fields))
            ->assertJsonPath('errors.student_code.0', 'ไม่อนุญาตให้แก้ไข รหัสนิสิต');

        $this->assertSame($before, (array) DB::table('students')->find(2));
    }

    private function actAsStudent(string $studentCode): void
    {
        $this->withToken(app(JwtIssuer::class)->issue([
            'role' => ['student'],
            'current_role' => 'student',
            'nontri_id' => $studentCode,
            'iat' => time(),
            'exp' => time() + 3600,
        ]));
    }

    public function test_restoring_renews_the_courses_and_the_study_year(): void
    {
        $this->fakeStudyPlan();
        DB::table('students')->where('id', 1)->update(['study_year' => 1, 'study_semester' => 1, 'study_period' => 'เก่า']);
        Storage::disk('local')->put('data/enrollments/1.json', '[]');
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students/restore', ['student_code' => '6500000001'])->assertOk();

        $student = DB::table('students')->where('id', 1)->first();
        $this->assertSame([5, 2], [(int) $student->study_year, (int) $student->study_semester]);
        $this->assertNotSame('เก่า', $student->study_period);
        $this->assertNotSame('[]', Storage::disk('local')->get('data/enrollments/1.json'));
    }

    public function test_a_student_stays_deleted_when_their_study_plan_cannot_be_read(): void
    {
        $this->mock(StudentStudyPlanStore::class)
            ->shouldReceive('courses')->andThrow(new RuntimeException('CMIS is down'));
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students/restore', ['student_code' => '6500000001'])->assertServerError();

        $this->assertNotNull(DB::table('students')->where('id', 1)->value('deleted_at'));
    }

    public function test_a_deleted_student_is_restored_with_their_notes(): void
    {
        $this->fakeStudyPlan();
        DB::table('notes')->insert([
            'id' => 1, 'student_id' => 1, 'note_type_id' => 1, 'created_by' => 'author', 'created_at' => now(),
        ]);
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students/restore', ['student_code' => '6500000001'])
            ->assertOk()
            ->assertJsonPath('data.id', 1)
            ->assertJsonPath('data.phone', '0812345678');

        $this->getJson('/api/students/1')->assertOk();
        $this->getJson('/api/notes?student_id=1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_a_deleted_student_can_be_restored(): void
    {
        foreach (['6500000001', '9999999999'] as $code) {
            $this->postJson('/api/students/restore', ['student_code' => $code])->assertNotFound();
        }
    }

    private function fakeStudyPlan(): void
    {
        $plan = json_decode(file_get_contents(__DIR__.'/../Fixtures/grade_generator/study_plan_3_courses.json'), true);
        $store = $this->mock(StudentStudyPlanStore::class);
        $store->shouldReceive('courses')->andReturn($plan);
        $store->shouldReceive('categories')->andReturn([]);
        $store->shouldReceive('hourRequirementNodeIds')->andReturn([]);
    }

    public function test_update_refuses_an_empty_department(): void
    {
        $this->patchJson('/api/students/1', ['system_department_id' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['system_department_id']);
    }
}
