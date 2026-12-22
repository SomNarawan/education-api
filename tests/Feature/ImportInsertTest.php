<?php

namespace Tests\Feature;

use App\Actions\Students\SaveStudent;
use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Jobs\ProcessGradeImport;
use App\Models\DataImport;
use App\Models\Student;
use App\Services\Auth\JwtIssuer;
use App\Services\StudyPlans\StudentStudyPlanStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * Student and grade imports through the API, writing real rows to the test
 * database and real JSON files to a fake disk. Only CMIS is stubbed: the
 * advisor list and the study plan's courses.
 */
class ImportInsertTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const PLAN = __DIR__.'/../Fixtures/grade_generator/study_plan_3_courses.json';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
        ]);

        $this->travelTo('2026-12-01 10:00:00');
        Storage::fake('local');
        // Imports work out each student's study year from the calendar term of today.
        Storage::disk('local')->put('data/academic_calendars/2026.json', json_encode([
            'academicYear' => 2026,
            'terms' => [
                ['code' => 'first', 'nameTh' => 'ภาคต้น', 'curriculum' => 'thai', 'startDate' => '2026-06-22', 'endDate' => '2026-11-02'],
                ['code' => 'second', 'nameTh' => 'ภาคปลาย', 'curriculum' => 'thai', 'startDate' => '2026-11-03', 'endDate' => '2027-03-30'],
            ],
        ]));
        $this->seedMasterData();
        DB::table('import_types')->insert([
            ['id' => 1, 'type' => 'student', 'status' => Status::ACTIVE, ...$this->auditColumns()],
            ['id' => 2, 'type' => 'grade', 'status' => Status::ACTIVE, ...$this->auditColumns()],
        ]);
        $this->insertDepartment(10);
        $this->insertDepartment(11);

        $cmis = $this->mock(CmisApi::class);
        $cmis->shouldReceive('getCurriculumPersonnel')->andReturn([
            ['external_id' => 'T001', 'full_name' => 'อ.ใจดี มีเมตตา', 'roles' => ['curriculum_instructor']],
        ]);
        // What the import form's drop-downs offer: curriculum 4 with its active plan 3.
        $cmis->shouldReceive('getCurriculums')->andReturn([
            [
                'id' => 4, 'code' => 'CUR-4', 'status' => 'published', 'is_international' => false,
                // A 4-year bachelor's curriculum first used in 2560 (2017), of department 10.
                'level' => 'bachelor', 'duration_years' => 4, 'start_year' => 2017, 'end_year' => null,
                'department_name_en' => 'Department 10', 'department_name_th' => 'ภาควิชา 10',
            ],
            ['id' => 5, 'code' => 'CUR-5', 'status' => 'draft', 'is_international' => false],
        ]);
        $cmis->shouldReceive('getCurriculumPlans')->with(4)->andReturn([
            ['id' => 3, 'name_th' => 'แผนปกติ', 'name_en' => 'Regular', 'status' => 'activate'],
            ['id' => 8, 'name_th' => 'แผนเก่า', 'name_en' => null, 'status' => 'deactivate'],
        ]);

        $plan = json_decode(file_get_contents(self::PLAN), true);
        $store = $this->mock(StudentStudyPlanStore::class);
        $store->shouldReceive('courses')->andReturn($plan);
        $store->shouldReceive('latestCourses')->andReturn($plan);
        $store->shouldReceive('categories')->andReturn([]);
        $store->shouldReceive('refreshForGradeImport')->andReturn($plan);
        $store->shouldReceive('hourRequirementNodeIds')->andReturn([]);
    }

    // ---------------------------------------------------------------- students

    public function test_student_import_inserts_new_students(): void
    {
        $response = $this->importStudents([
            $this->studentRow(['6700000001', 3 => 'สมชาย', 4 => 'ใจดี']),
            $this->studentRow(['6700000002', 2 => 'นางสาว', 3 => 'สมหญิง', 4 => 'รักเรียน']),
        ]);

        $response->assertOk()
            ->assertHeader('X-Import-Total', '2')
            ->assertHeader('X-Import-Success', '2')
            ->assertHeader('X-Import-Failed', '0');

        $this->assertDatabaseCount('students', 2);
        $this->assertDatabaseHas('students', [
            'student_code' => '6700000001',
            'first_name_th' => 'สมชาย',
            'title_id' => 1,
            'system_department_id' => 10,
            'curriculum_id' => 4,
            'study_plan_id' => 3,
            'entry_year' => 2024, // 2567 in the file is B.E.; stored as C.E.
        ]);
        $this->assertDatabaseHas('students', ['student_code' => '6700000002', 'title_id' => 3]);

        // A new student starts with empty enrolment files for the plan.
        foreach (DB::table('students')->pluck('id') as $studentId) {
            Storage::disk('local')->assertExists("data/enrollments/{$studentId}.json");
        }
    }

    public function test_student_import_records_the_import(): void
    {
        $id = (int) $this->importStudents([$this->studentRow(['6700000001'])])
            ->headers->get('X-Import-Id');

        $import = DataImport::query()->findOrFail($id);
        $this->assertSame(1, $import->import_type_id);
        $this->assertSame(10, $import->system_department_id);

        // The history shows the department of each student import.
        $this->withToken($this->token())
            ->getJson('/api/imports?type=student')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.system_department_id', 10);
        $this->assertSame(1, $import->success_count);
        $this->assertSame(0, $import->failed_count);
        $this->assertSame('admin', $import->imported_by);
        $this->assertSame('students.xlsx', $import->file_name);
    }

    public function test_student_import_maps_the_advisor_name_to_the_teacher_id(): void
    {
        $this->importStudents([$this->studentRow(['6700000001', 10 => 'อ.ใจดี มีเมตตา'])])->assertOk();

        $this->assertDatabaseHas('students', [
            'student_code' => '6700000001',
            'teacher_id' => 'T001',
            'teacher_full_name' => 'อ.ใจดี มีเมตตา',
        ]);
    }

    public function test_student_import_updates_an_existing_code_instead_of_inserting_a_duplicate(): void
    {
        $this->insertStudent(['id' => 50, 'student_code' => '6700000001', 'first_name_th' => 'ชื่อเดิม', 'system_department_id' => 10]);

        $this->importStudents([$this->studentRow(['6700000001', 3 => 'ชื่อใหม่'])])
            ->assertOk()
            ->assertHeader('X-Import-Success', '1');

        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseHas('students', ['id' => 50, 'first_name_th' => 'ชื่อใหม่']);
    }

    public function test_a_row_with_a_deleted_students_code_says_to_restore_them(): void
    {
        $this->insertStudent(['id' => 50, 'student_code' => '6700000001', 'system_department_id' => 10, 'deleted_at' => now()]);

        $response = $this->importStudents([$this->studentRow(['6700000001'])])
            ->assertOk()
            ->assertHeader('X-Import-Failed', '1');

        $result = SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));
        $row = array_slice($result->rows(1), 2)[0];
        $this->assertStringContainsString('กรุณากู้คืนก่อนนำเข้า', (string) end($row));
    }

    public function test_a_row_with_a_deleted_students_id_card_names_them(): void
    {
        $this->insertStudent([
            'id' => 50, 'student_code' => '6700000009', 'student_id_card' => '1100000000001',
            'system_department_id' => 10, 'deleted_at' => now(),
        ]);

        $response = $this->importStudents([$this->studentRow(['6700000001', 1 => '1100000000001'])])
            ->assertOk()
            ->assertHeader('X-Import-Failed', '1');

        $result = SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));
        $row = array_slice($result->rows(1), 2)[0];
        $this->assertStringContainsString('รหัสนิสิต 6700000009 ซึ่งถูกลบไปแล้ว', (string) end($row));
    }

    public function test_the_result_says_what_was_done_with_each_saved_row(): void
    {
        $this->insertStudent(['student_code' => '6700000001', 'system_department_id' => 10]);

        $response = $this->importStudents([
            $this->studentRow(['6700000001']),
            $this->studentRow(['6700000002']),
        ])->assertOk()->assertHeader('X-Import-Moved', '0');

        $this->assertSame(
            ['อัปเดตข้อมูลนิสิตเดิม', 'เพิ่มนิสิตใหม่'],
            array_map(fn (array $row) => end($row), $this->successRows($response)),
        );
    }

    public function test_moving_an_existing_student_is_allowed_and_reported(): void
    {
        $this->insertStudent([
            'id' => 50, 'student_code' => '6700000001', 'system_department_id' => 11,
            'curriculum_id' => 9, 'curriculum_code' => 'CUR-9', 'study_plan_id' => 7, 'study_plan_name_th' => 'แผนเดิม',
        ]);

        $response = $this->importStudents([$this->studentRow(['6700000001'])])
            ->assertOk()
            ->assertHeader('X-Import-Success', '1')
            ->assertHeader('X-Import-Moved', '1');

        $this->assertDatabaseHas('students', ['id' => 50, 'system_department_id' => 10, 'curriculum_id' => 4, 'study_plan_id' => 3]);
        $this->assertSame(
            'อัปเดตข้อมูลนิสิตเดิม และย้ายจาก ภาควิชาภาควิชา 11 / CUR-9 / แผนเดิม ไปที่ ภาควิชาภาควิชา 10 / CUR-4 / แผนปกติ',
            end($this->successRows($response)[0]),
        );
    }

    public function test_invalid_rows_are_not_inserted_and_the_valid_rows_still_are(): void
    {
        $response = $this->importStudents([
            $this->studentRow(['6700000001']),
            $this->studentRow(['67000X', 3 => '', 8 => 'not-an-email']),
            $this->studentRow(['6700000003', 2 => 'ด.ช.']),
        ]);

        $response->assertOk()
            ->assertHeader('X-Import-Total', '3')
            ->assertHeader('X-Import-Success', '1')
            ->assertHeader('X-Import-Failed', '2');

        $this->assertSame(['6700000001'], DB::table('students')->pluck('student_code')->all());

        // The result workbook lists the failed rows with their reasons.
        $result = SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));
        $failed = array_slice($result->rows(1), 2); // two header rows
        $this->assertSame(['67000X', '6700000003'], array_column($failed, 0));
        foreach ($failed as $row) {
            $this->assertNotSame('', trim((string) end($row)), "row {$row[0]} has no reason");
        }
    }

    public function test_a_phone_that_lost_its_leading_zero_gets_it_back(): void
    {
        $this->importStudents([$this->studentRow(['6700000001', 7 => '812345678', 17 => '899999999'])])
            ->assertOk()
            ->assertHeader('X-Import-Success', '1');

        $this->assertDatabaseHas('students', [
            'student_code' => '6700000001',
            'phone' => '0812345678',
            'guardian_phone' => '0899999999',
        ]);
    }

    public function test_a_phone_of_the_wrong_length_is_still_rejected(): void
    {
        $this->importStudents([$this->studentRow(['6700000001', 7 => '12345'])])
            ->assertOk()
            ->assertHeader('X-Import-Failed', '1');

        $this->assertDatabaseCount('students', 0);
    }

    public function test_a_repeated_student_code_in_one_file_fails_and_keeps_the_first_row(): void
    {
        $response = $this->importStudents([
            $this->studentRow(['6700000001', 4 => 'แถวแรก']),
            $this->studentRow(['6700000001', 4 => 'แถวสอง']),
        ]);

        $response->assertOk()
            ->assertHeader('X-Import-Success', '1')
            ->assertHeader('X-Import-Failed', '1');
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseHas('students', ['student_code' => '6700000001', 'last_name_th' => 'แถวแรก']);

        $failed = $this->failedRows($response);
        $this->assertSame('แถว 4: รหัสนิสิตซ้ำกับแถว 3 ในไฟล์เดียวกัน', end($failed[0]));
    }

    public function test_a_repeated_id_card_in_one_file_points_at_the_first_row(): void
    {
        $response = $this->importStudents([
            $this->studentRow(['6700000001', 1 => '1100000000001']),
            $this->studentRow(['6700000002', 1 => '1100000000001']),
        ]);

        $response->assertOk()
            ->assertHeader('X-Import-Success', '1')
            ->assertHeader('X-Import-Failed', '1');
        $this->assertDatabaseMissing('students', ['student_code' => '6700000002']);

        $failed = $this->failedRows($response);
        $this->assertSame('แถว 4: เลขบัตรประชาชนซ้ำกับแถว 3 ในไฟล์เดียวกัน', end($failed[0]));
    }

    public function test_a_name_that_does_not_resolve_is_reported_once(): void
    {
        $response = $this->importStudents([
            $this->studentRow(['6700000001', 2 => 'คุณ', 11 => 'ไม่มีช่องทางนี้', 18 => '']),
            $this->studentRow(['6700000002', 9 => 'สองห้าหกเจ็ด']),
        ]);

        $failed = $this->failedRows($response);
        $this->assertSame(
            'แถว 3: ไม่พบคำนำหน้า "คุณ" ในระบบ; ไม่พบช่องทางรับเข้า "ไม่มีช่องทางนี้" ในระบบ; สถานะปัจจุบัน จำเป็นต้องระบุ',
            end($failed[0]),
        );
        $this->assertSame('แถว 4: ปีเข้าเรียน ต้องเป็นปี พ.ศ. 4 หลัก เช่น 2569', end($failed[1]));
    }

    public function test_columns_after_the_template_are_ignored(): void
    {
        $response = $this->importStudents(
            [[...$this->studentRow(['6700000001']), 'หมายเหตุใดๆ']],
            headers: fn (array $rows) => [[...$rows[0], ''], [...$rows[1], 'หมายเหตุ']],
        );

        $response->assertOk()->assertHeader('X-Import-Success', '1');
        $this->assertDatabaseHas('students', ['student_code' => '6700000001']);
    }

    public function test_a_missing_template_column_still_fails_the_file(): void
    {
        $this->importStudents(
            [array_slice($this->studentRow(['6700000001']), 0, 18)],
            headers: fn (array $rows) => [array_slice($rows[0], 0, 18), array_slice($rows[1], 0, 18)],
        )
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', __('errors.import.student_header_invalid'));
    }

    public function test_student_import_saves_the_curriculum_and_plan_from_cmis_not_from_the_request(): void
    {
        $this->importStudents([$this->studentRow(['6700000001'])], fields: [
            'curriculum_code' => 'FORGED',
            'study_plan_name_th' => 'FORGED',
            'is_international' => 1,
        ])->assertOk();

        $this->assertDatabaseHas('students', [
            'student_code' => '6700000001',
            'curriculum_code' => 'CUR-4',
            'study_plan_name_th' => 'แผนปกติ',
            'is_international' => 0,
        ]);
        $this->assertDatabaseHas('imports', ['curriculum_code' => 'CUR-4', 'curriculum_plan_name_th' => 'แผนปกติ']);
    }

    #[DataProvider('unavailableSelections')]
    public function test_a_selection_the_drop_downs_do_not_offer_is_rejected_without_recording_anything(array $fields, string $field): void
    {
        $this->importStudents([$this->studentRow(['6700000001'])], fields: $fields)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('imports', 0);
        $this->assertDatabaseCount('students', 0);
    }

    public static function unavailableSelections(): array
    {
        return [
            'unknown curriculum' => [['curriculum_id' => 77], 'curriculum_id'],
            'draft curriculum' => [['curriculum_id' => 5], 'curriculum_id'],
            'plan of another curriculum' => [['study_plan_id' => 99], 'study_plan_id'],
            'deactivated plan' => [['study_plan_id' => 8], 'study_plan_id'],
            'unknown department' => [['system_department_id' => 999], 'system_department_id'],
            'curriculum of another department' => [['system_department_id' => 11], 'system_department_id'],
        ];
    }

    /**
     * Today is 2026-12-01, in academic year 2569 (2026); curriculum 4 is a
     * 4-year bachelor's curriculum first used in 2560.
     */
    #[DataProvider('studentTimelines')]
    public function test_a_row_must_fit_the_calendar_and_the_curriculum(array $overrides, ?string $reason): void
    {
        $response = $this->importStudents([$this->studentRow($overrides)])->assertOk();

        if ($reason === null) {
            $response->assertHeader('X-Import-Success', '1');

            return;
        }

        $response->assertHeader('X-Import-Failed', '1');
        $this->assertSame("แถว 3: {$reason}", end($this->failedRows($response)[0]));
        $this->assertDatabaseCount('students', 0);
    }

    public static function studentTimelines(): array
    {
        $graduated = 18;
        $retired = 18;

        return [
            'studying, first year' => [['6900000001', 9 => '2569'], null],
            'studying, eighth year' => [['6200000001', 9 => '2562'], null],
            'studying, ninth year' => [['6100000001', 9 => '2561'], 'สถานะกำลังศึกษา แต่ปีเข้าเรียน 2561 ทำให้เป็นชั้นปีที่ 9 เกินระยะเวลาศึกษาสูงสุด 8 ปี'],
            'studying, next year' => [['7000000001', 9 => '2570'], 'ปีเข้าเรียน 2570 เกินปีการศึกษาปัจจุบัน (2569)'],
            'graduated in the fourth year' => [['6600000001', 9 => '2566', $graduated => 'จบการศึกษา'], null],
            'graduated in the first year' => [['6900000001', 9 => '2569', $graduated => 'จบการศึกษา'], 'สถานะจบการศึกษา แต่ปีเข้าเรียน 2569 เพิ่งถึงชั้นปีที่ 1 (ต้องถึงชั้นปีที่ 4 ขึ้นไป)'],
            'graduated, next year' => [['7000000001', 9 => '2570', $graduated => 'จบการศึกษา'], 'ปีเข้าเรียน 2570 เกินปีการศึกษาปัจจุบัน (2569)'],
            'retired long ago' => [['6000000001', 9 => '2560', $retired => 'พ้นสภาพนิสิต'], null],
            'retired, next year' => [['7000000001', 9 => '2570', $retired => 'พ้นสภาพนิสิต'], 'ปีเข้าเรียน 2570 เกินปีการศึกษาปัจจุบัน (2569)'],
            'before the curriculum' => [['5900000001', 9 => '2559', $retired => 'พ้นสภาพนิสิต'], 'ปีเข้าเรียน 2559 ก่อนปีที่หลักสูตร CUR-4 เริ่มใช้ (2560) กรุณาเลือกหลักสูตรที่นิสิตเข้าศึกษา'],
            'code of another year' => [['6500000001', 9 => '2569'], 'รหัสนิสิต 6500000001 ไม่ตรงกับปีเข้าเรียน 2569 (รหัสควรขึ้นต้นด้วย 69)'],
            'short code' => [['123'], 'รหัสนิสิต ต้องเป็นตัวเลข 10 หลัก'],
            'C.E. year' => [['6700000001', 9 => '2024'], 'ปีเข้าเรียน ต้องเป็นปี พ.ศ. 4 หลัก เช่น 2569'],
            'two-digit year' => [['6700000001', 9 => '67'], 'ปีเข้าเรียน ต้องเป็นปี พ.ศ. 4 หลัก เช่น 2569'],
        ];
    }

    public function test_teacher_cannot_import_students(): void
    {
        $this->importStudents([$this->studentRow(['6700000001'])], ['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1])
            ->assertForbidden();

        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('imports', 0);
    }

    public function test_student_import_rejects_a_non_xlsx_file_without_recording_anything(): void
    {
        $this->withToken($this->token())
            ->post('/api/students/import', [
                ...$this->studentImportFields(),
                'file' => UploadedFile::fake()->create('students.csv', 1, 'text/csv'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('imports', 0);
    }

    public function test_the_student_template_keeps_its_examples_out_of_the_imported_sheet(): void
    {
        $template = $this->template('/api/students/import/template?curriculum_id=4');

        $this->assertSame(['Sheet1', 'Master Data', 'ตัวอย่าง'], $template->sheetNames());
        $this->assertCount(2, $template->rows(0), 'Sheet1 has only its two header rows');

        // The examples are ones the import accepts.
        $examples = $this->exampleRows($template, 19);
        $this->assertCount(2, $examples);
        $this->importStudents($examples)
            ->assertOk()
            ->assertHeader('X-Import-Success', '2')
            ->assertHeader('X-Import-Failed', '0');
    }

    // ------------------------------------------------------------------ grades

    public function test_the_grade_template_keeps_its_examples_out_of_the_imported_sheet(): void
    {
        $template = $this->template('/api/grades/import/template');

        $this->assertSame(['Sheet1', 'Master Data', 'ตัวอย่าง'], $template->sheetNames());
        $this->assertSame([['รหัสนิสิต', 'รหัสวิชา', 'ประเภท', 'เกรด', 'ปี', 'เทอม']], $template->rows(0));

        // The examples are ones the import accepts.
        $examples = $this->exampleRows($template, 6);
        $this->assertCount(2, $examples);
        $this->insertStudent(['student_code' => $examples[0][0], 'entry_year' => (int) $examples[0][4] - 543, 'curriculum_id' => 4, 'study_plan_id' => 3, 'system_department_id' => 10]);
        $this->importGrades(array_map(
            // Sheet1 of the template has no หมู่เรียน column; importGrades() does.
            fn (array $row): array => [$row[0], $row[1], $row[2], '1', $row[3], $row[4], $row[5]],
            $examples,
        ))->assertStatus(202);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::COMPLETED, $import->status);
        $this->assertSame(2, $import->success_count);
    }

    public function test_grade_import_writes_grades_and_updates_the_students_summary(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);

        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'C', '1', 'B+', '2565', 'ภาคต้น'],
            ['6520500001', '02204171', 'C', '1', 'F', '2565', 'ภาคต้น'],
        ])
            ->assertStatus(202);

        // QUEUE_CONNECTION=sync in tests: the job has already run.
        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::COMPLETED, $import->status);
        $this->assertSame(3, $import->success_count);
        $this->assertSame(0, $import->failed_count);

        $attempts = json_decode(Storage::disk('local')->get("data/grade_attempts/{$id}.json"), true);
        $this->assertCount(3, $attempts['grade_attempts']);
        $this->assertSame($import->id, $attempts['source_import_id']);

        $student = DB::table('students')->find($id);
        $this->assertGreaterThan(0, (float) $student->gpax);
        $this->assertGreaterThan(0, (int) $student->passed_credits);

        // The same data is now readable through the id route.
        $this->withToken($this->token())
            ->getJson("/api/students/{$id}/enrollments")
            ->assertOk()
            ->assertJsonPath('data.student_code', '6520500001');
    }

    public function test_a_grade_import_waiting_for_a_worker_is_queued_until_the_worker_starts(): void
    {
        $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);
        Queue::fake();

        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
        ])
            ->assertStatus(202)
            ->assertJsonPath('data.status', Status::QUEUED);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::QUEUED, $import->status);

        // The worker picks it up later: processing starts then.
        $this->travel(5)->minutes();
        $job = null;
        Queue::assertPushed(ProcessGradeImport::class, function (ProcessGradeImport $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });
        app()->call([$job, 'handle']);

        $import->refresh();
        $this->assertSame(Status::COMPLETED, $import->status);
        $this->assertSame(now()->format('Y-m-d H:i'), $import->started_at->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function unreadableGradeFiles(): array
    {
        return [
            'missing on the server' => [null, 'ไม่พบไฟล์ที่อัปโหลดบนเซิร์ฟเวอร์'],
            'empty' => ['', 'ไฟล์ที่ได้รับว่างเปล่า (0 ไบต์)'],
            'not an xlsx' => ['not a spreadsheet', 'ไฟล์ที่ได้รับมีขนาด 17 ไบต์ ตัวอ่านไฟล์แจ้งว่า Unknown archive format'],
        ];
    }

    #[DataProvider('unreadableGradeFiles')]
    public function test_a_grade_file_that_cannot_be_read_records_why(?string $storedContent, string $reason): void
    {
        Queue::fake();
        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
        ])->assertStatus(202);

        $job = null;
        Queue::assertPushed(ProcessGradeImport::class, function (ProcessGradeImport $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });

        // What the worker finds in place of the upload.
        if ($storedContent === null) {
            Storage::disk('local')->delete($job->sourcePath);
        } else {
            Storage::disk('local')->put($job->sourcePath, $storedContent);
        }

        app()->call([$job, 'handle']);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::FAILED, $import->status);
        $this->assertSame(
            'ไม่สามารถอ่านไฟล์ได้ กรุณาใช้ไฟล์ .xlsx ที่บันทึกจาก Excel เช่นไฟล์ Template (สาเหตุ: '.$reason.')',
            $import->error_message,
        );
        $this->assertStringNotContainsString(Storage::disk('local')->path(''), $import->error_message);
    }

    public function test_grade_rows_that_cannot_be_imported_fail_and_the_rest_are_saved(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);
        $otherCurriculumId = $this->insertStudent(['student_code' => '6520500009', 'curriculum_id' => 99, 'study_plan_id' => 3, 'system_department_id' => 10]);

        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'C', '1', 'Z', '2565', 'ภาคต้น'],   // unknown grade
            ['6599999999', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],   // no such student
            ['6520500009', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],   // other curriculum
        ])->assertStatus(202);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::COMPLETED_WITH_ERRORS, $import->status);
        $this->assertSame(1, $import->success_count);
        $this->assertSame(3, $import->failed_count);

        $disk = Storage::disk('local');
        $this->assertCount(1, json_decode($disk->get("data/grade_attempts/{$id}.json"), true)['grade_attempts']);
        $disk->assertMissing("data/grade_attempts/{$otherCurriculumId}.json");
        // Nothing is written under the codes from the file.
        $this->assertSame(["data/grade_attempts/{$id}.json"], $disk->files('data/grade_attempts'));
    }

    public function test_grade_study_years_count_from_the_students_entry_year(): void
    {
        // Entered 2569; the curriculum's plan years start at 2565.
        $id = $this->insertStudent(['student_code' => '6920500001', 'entry_year' => 2026, 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 1, 'study_semester' => 2, 'system_department_id' => 10]);

        $this->importGrades([
            ['6920500001', '01417167', 'C', '1', 'A', '2569', 'ภาคต้น'],
        ])->assertStatus(202);

        $attempts = json_decode(Storage::disk('local')->get("data/grade_attempts/{$id}.json"), true)['grade_attempts'];
        // Counted from the plan's 2565 it was year 5.
        $this->assertSame([1], array_column($attempts, 'study_year'));
    }

    public function test_the_fix_command_removes_grades_stored_before_terms_were_checked(): void
    {
        $id = $this->insertStudent(['student_code' => '6920500001', 'entry_year' => 2026, 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 1, 'study_semester' => 2, 'system_department_id' => 10]);
        $this->importGrades([
            ['6920500001', '01417167', 'C', '1', 'A', '2569', 'ภาคต้น'],
        ])->assertStatus(202);

        // Grades stored by the import before it checked terms: one before
        // entry (an F) and one in a term not reached yet, with old study years.
        $disk = Storage::disk('local');
        $path = "data/grade_attempts/{$id}.json";
        $stored = json_decode($disk->get($path), true);
        [$valid] = $stored['grade_attempts'];
        $stored['grade_attempts'] = [
            [...$valid, 'study_year' => 5],
            [...$valid, 'course_code' => '01420111', 'grade_letter' => 'F', 'grade_point' => 0.0, 'academic_year' => 2022, 'study_year' => 1],
            [...$valid, 'course_code' => '02204171', 'academic_year' => 2027, 'study_year' => 6],
        ];
        $disk->put($path, json_encode($stored));

        // Without --apply nothing changes.
        $this->artisan('grades:fix-imported-terms')
            ->expectsOutputToContain('6920500001')
            ->assertSuccessful();
        $this->assertCount(3, json_decode($disk->get($path), true)['grade_attempts']);

        $this->artisan('grades:fix-imported-terms', ['--apply' => true])->assertSuccessful();

        $attempts = json_decode($disk->get($path), true)['grade_attempts'];
        $this->assertSame(['01417167'], array_column($attempts, 'course_code'));
        $this->assertSame([1], array_column($attempts, 'study_year'));
        // The F before entry no longer pulls the GPAX down.
        $this->assertEquals(4.0, (float) DB::table('students')->where('id', $id)->value('gpax'));

        $this->artisan('grades:fix-imported-terms')
            ->expectsOutput('ไม่พบเกรดที่ต้องแก้')
            ->assertSuccessful();
    }

    public function test_a_grade_import_job_ends_before_the_queue_hands_it_to_another_worker(): void
    {
        $job = new ProcessGradeImport(1, 'source.xlsx');

        $this->assertGreaterThan(0, $job->timeout);
        $this->assertLessThan(config('queue.connections.database.retry_after'), $job->timeout);
    }

    public function test_a_grade_row_of_a_term_the_student_cannot_have_studied_fails(): void
    {
        $id = $this->insertStudent(['student_code' => '6920500001', 'entry_year' => 2026, 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 1, 'study_semester' => 2, 'system_department_id' => 10]);

        // Today is 2569 ภาคปลาย in the calendar of setUp().
        $this->importGrades([
            ['6920500001', '01417167', 'C', '1', 'A', '2569', 'ภาคต้น'],
            ['6920500001', '01420111', 'C', '1', 'B+', '2569', 'ภาคปลาย'],
            ['6920500001', '02204171', 'C', '1', 'B', '2565', 'ภาคต้น'],
            ['6920500001', '02204171', 'C', '1', 'B', '2569', 'ภาคฤดูร้อน'],
        ])->assertStatus(202);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::COMPLETED_WITH_ERRORS, $import->status);
        $this->assertSame(2, $import->success_count);
        $this->assertSame(2, $import->failed_count);
        $this->assertCount(2, json_decode(Storage::disk('local')->get("data/grade_attempts/{$id}.json"), true)['grade_attempts']);

        $result = SimpleXLSX::parseData(Storage::disk('local')->get($import->file_result_path));
        $this->assertSame([
            'แถว 4: ปีการศึกษา 2565 ก่อนปีที่นิสิตเข้าศึกษา (2569)',
            'แถว 5: ภาคฤดูร้อน 2569 ยังไม่ถึง (ภาคการศึกษาปัจจุบันคือ ภาคปลาย 2569)',
        ], array_map(fn (array $row): string => (string) end($row), array_slice($result->rows(1), 1)));
    }

    public function test_a_grade_row_needs_a_known_registration_type(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);

        $this->importGrades([
            ['6520500001', '01417167', 'c', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'Audit', '1', 'S', '2565', 'ภาคต้น'],
            ['6520500001', '02204171', 'Z', '1', 'B', '2565', 'ภาคต้น'],
            ['6520500001', '01355101', '', '1', 'B', '2565', 'ภาคต้น'],
        ])->assertStatus(202);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(2, $import->success_count);
        $attempts = json_decode(Storage::disk('local')->get("data/grade_attempts/{$id}.json"), true)['grade_attempts'];
        $this->assertEqualsCanonicalizing(['credit', 'audit'], array_column($attempts, 'enrollment_type'));

        $result = SimpleXLSX::parseData(Storage::disk('local')->get($import->file_result_path));
        $this->assertSame([
            'แถว 4: ประเภท Z ไม่รองรับ ใช้ C (นับหน่วยกิต) หรือ A (Audit)',
            'แถว 5: กรุณาระบุประเภท (C หรือ A)',
        ], array_map(fn (array $row): string => (string) end($row), array_slice($result->rows(1), 1)));
    }

    public function test_rows_giving_one_course_two_grades_in_a_term_fail(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);

        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'C', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'C', '1', 'C', '2565', 'ภาคต้น'],
            // The same grade twice is stored once.
            ['6520500001', '02204171', 'C', '1', 'B', '2565', 'ภาคต้น'],
            ['6520500001', '02204171', 'C', '1', 'B', '2565', 'ภาคต้น'],
        ])->assertStatus(202);

        $import = DataImport::query()->latest('id')->firstOrFail();
        $this->assertSame(Status::COMPLETED_WITH_ERRORS, $import->status);
        $this->assertSame(3, $import->success_count);
        $this->assertSame(2, $import->failed_count);
        $attempts = json_decode(Storage::disk('local')->get("data/grade_attempts/{$id}.json"), true)['grade_attempts'];
        $this->assertEqualsCanonicalizing(['01417167', '02204171'], array_column($attempts, 'course_code'));

        $result = SimpleXLSX::parseData(Storage::disk('local')->get($import->file_result_path));
        $reason = 'วิชา 01420111 ภาคต้น 2565 มีหลายแถวที่เกรดหรือประเภทไม่ตรงกัน (แถว 3, 4) กรุณาแก้ให้เหลือแถวเดียว';
        $this->assertSame(
            ["แถว 3: {$reason}", "แถว 4: {$reason}"],
            array_map(fn (array $row): string => (string) end($row), array_slice($result->rows(1), 1)),
        );
    }

    public function test_a_file_that_is_not_an_excel_workbook_fails_with_a_plain_message(): void
    {
        $path = Storage::disk('local')->path('grades.xlsx');
        file_put_contents($path, "รหัสนิสิต,รหัสวิชา\n6520500001,01417167\n");

        $this->withToken($this->token())->post('/api/grades/import', [
            'curriculum_id' => 4,
            'curriculum_name' => 'วิศวกรรมคอมพิวเตอร์',
            'file' => new UploadedFile($path, 'grades.xlsx', null, null, true),
        ], ['Accept' => 'application/json']);

        $this->assertSame(
            'ไม่สามารถอ่านไฟล์ได้ กรุณาใช้ไฟล์ .xlsx ที่บันทึกจาก Excel เช่นไฟล์ Template'
                .' (สาเหตุ: ไฟล์ที่ได้รับมีขนาด 73 ไบต์ ตัวอ่านไฟล์แจ้งว่า Unknown archive format)',
            DataImport::query()->latest('id')->firstOrFail()->error_message,
        );
    }

    public function test_the_recalculate_command_regenerates_the_grade_files(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);
        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
        ])->assertStatus(202);
        $disk = Storage::disk('local');
        $path = "data/enrollments/{$id}.json";
        $generated = $disk->get($path);
        // A file written before the generator added a field.
        $disk->put($path, json_encode(array_map(function (array $record): array {
            unset($record['credit_unit']);

            return $record;
        }, json_decode($generated, true))));

        $this->artisan('grades:recalculate', ['--student' => ['6520500001']])
            ->expectsOutputToContain('คำนวณใหม่แล้ว 1 คน')
            ->assertSuccessful();

        $this->assertSame(json_decode($generated, true), json_decode($disk->get($path), true));
    }

    public function test_changing_the_student_code_keeps_the_imported_grades(): void
    {
        $id = $this->insertStudent(['student_code' => '6520500001', 'curriculum_id' => 4, 'study_plan_id' => 3, 'study_year' => 2, 'study_semester' => 1, 'system_department_id' => 10]);
        $this->importGrades([
            ['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น'],
            ['6520500001', '01420111', 'C', '1', 'B+', '2565', 'ภาคต้น'],
        ])->assertStatus(202);

        // Before the files were named by id, this left the grades under the
        // old code and regenerated an empty enrolment list.
        app(SaveStudent::class)->update(Student::query()->findOrFail($id), ['student_code' => '6520500099']);

        $disk = Storage::disk('local');
        $this->assertSame(["data/grade_attempts/{$id}.json"], $disk->files('data/grade_attempts'));
        $this->assertCount(2, json_decode($disk->get("data/grade_attempts/{$id}.json"), true)['grade_attempts']);
        $this->assertGreaterThan(0, (float) DB::table('students')->where('id', $id)->value('gpax'));

        $graded = array_filter(
            $this->withToken($this->token())->getJson("/api/students/{$id}/enrollments")
                ->assertOk()
                ->assertJsonPath('data.student_code', '6520500099')
                ->json('data.enrollment'),
            fn (array $row): bool => in_array($row['grade_letter'] ?? null, ['A', 'B+'], true),
        );
        $this->assertCount(2, $graded);
    }

    public function test_teacher_cannot_import_grades(): void
    {
        $this->importGrades([['6520500001', '01417167', 'C', '1', 'A', '2565', 'ภาคต้น']], ['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1])
            ->assertForbidden();

        $this->assertDatabaseCount('imports', 0);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * The 19 template columns: code, id card, title, first/last name (th, en),
     * phone, email, entry year, advisor, admission channel, high school,
     * guardian title/first/last name, relationship, guardian phone, status.
     */
    private function studentRow(array $overrides): array
    {
        return array_replace([
            '6700000001', '', 'นาย', 'ทดสอบ', 'นำเข้า', 'Test', 'Import', '0812345678',
            'test@ku.th', '2567', '', 'รับตรงเขตพื้นที่ (Quota)', '', '', '', '', '', '', 'กำลังศึกษา',
        ], $overrides);
    }

    private function template(string $url): SimpleXLSX
    {
        $response = $this->withToken($this->token())->get($url);
        $response->assertOk();
        // A cached copy would hide a changed template.
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    /**
     * The example rows of a template's ตัวอย่าง sheet: those under the header
     * row, up to the blank row before the column notes.
     */
    private function exampleRows(SimpleXLSX $template, int $columnCount): array
    {
        $rows = $template->rows(2);
        $examples = [];

        foreach (array_slice($rows, 4) as $row) {
            if (implode('', $row) === '') {
                break;
            }

            $examples[] = array_map(fn (mixed $value): string => (string) $value, array_slice($row, 0, $columnCount));
        }

        return $examples;
    }

    private function studentImportFields(): array
    {
        return [
            'system_department_id' => 10,
            'curriculum_id' => 4,
            'study_plan_id' => 3,
        ];
    }

    /**
     * @param  ?callable(array): array  $headers  changes the two header rows taken from the template
     * @param  array<string, mixed>  $fields  form fields that replace or add to studentImportFields()
     */
    private function importStudents(array $rows, array $claims = [], ?callable $headers = null, array $fields = []): TestResponse
    {
        // Start from the real template so the headers match what users fill in.
        $template = $this->withToken($this->token())
            ->get('/api/students/import/template?curriculum_id=4');
        $template->assertOk();
        $headers = ($headers ?? fn (array $rows) => $rows)(
            array_slice(SimpleXLSX::parseData(file_get_contents($template->baseResponse->getFile()->getPathname()))->rows(0), 0, 2),
        );

        $path = Storage::disk('local')->path('students.xlsx');
        SimpleXLSXGen::fromArray([
            ...$headers,
            ...array_map(fn (array $row) => array_map(fn ($v) => SimpleXLSXGen::raw((string) $v), $row), $rows),
        ], 'Sheet1')->saveAs($path);

        return $this->withToken($this->token($claims))->post('/api/students/import', [
            ...$this->studentImportFields(),
            ...$fields,
            'file' => new UploadedFile($path, 'students.xlsx', null, null, true),
        ], ['Accept' => 'application/json']);
    }

    /** Rows of the result workbook's Fail sheet, below its two header rows. */
    private function successRows(TestResponse $response): array
    {
        $result = SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));

        return array_slice($result->rows(0), 2);
    }

    private function failedRows(TestResponse $response): array
    {
        $result = SimpleXLSX::parseData(file_get_contents($response->baseResponse->getFile()->getPathname()));

        return array_slice($result->rows(1), 2);
    }

    private function importGrades(array $rows, array $claims = []): TestResponse
    {
        $path = Storage::disk('local')->path('grades.xlsx');
        SimpleXLSXGen::fromArray([
            ['STDID', 'SUBID', 'REGISTYPE', 'SEC', 'GRADE', 'YEAR', 'SEMESTER'],
            ...array_map(fn (array $row) => array_map(fn ($v) => SimpleXLSXGen::raw((string) $v), $row), $rows),
        ], 'Sheet1')->saveAs($path);

        return $this->withToken($this->token($claims))->post('/api/grades/import', [
            'curriculum_id' => 4,
            'curriculum_name' => 'วิศวกรรมคอมพิวเตอร์',
            'file' => new UploadedFile($path, 'grades.xlsx', null, null, true),
        ], ['Accept' => 'application/json']);
    }

    private function token(array $claims = []): string
    {
        $claims = $claims ?: ['role' => ['admin'], 'nontri_id' => 'admin'];

        return app(JwtIssuer::class)->issue($claims + [
            'current_role' => $claims['role'][0],
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
