<?php

namespace Tests\Feature;

use App\Actions\Students\SaveStudent;
use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Models\DataImport;
use App\Models\Student;
use App\Services\Auth\JwtIssuer;
use App\Services\StudyPlans\StudentStudyPlanStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

        $cmis = $this->mock(CmisApi::class);
        $cmis->shouldReceive('getCurriculumPersonnel')->andReturn([
            ['external_id' => 'T001', 'full_name' => 'อ.ใจดี มีเมตตา', 'roles' => ['curriculum_instructor']],
        ]);
        // What the import form's drop-downs offer: curriculum 4 with its active plan 3.
        $cmis->shouldReceive('getCurriculums')->andReturn([
            ['id' => 4, 'code' => 'CUR-4', 'status' => 'published', 'is_international' => false],
            ['id' => 5, 'code' => 'CUR-5', 'status' => 'draft', 'is_international' => false],
        ]);
        $cmis->shouldReceive('getCurriculumPlans')->with(4)->andReturn([
            ['id' => 3, 'name_th' => 'แผนปกติ', 'name_en' => 'Regular', 'status' => 'activate'],
            ['id' => 8, 'name_th' => 'แผนเก่า', 'name_en' => null, 'status' => 'deactivate'],
        ]);

        $plan = json_decode(file_get_contents(self::PLAN), true);
        $store = $this->mock(StudentStudyPlanStore::class);
        $store->shouldReceive('courses')->andReturn($plan);
        $store->shouldReceive('categories')->andReturn([]);
        $store->shouldReceive('refreshForGradeImport')->andReturn($plan);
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
        $this->assertSame('แถว 4: ปีเข้าเรียน ต้องเป็นจำนวนเต็ม', end($failed[1]));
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

    // ------------------------------------------------------------------ grades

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
            'test@ku.th', '2567', '', 'โควตา', '', '', '', '', '', '', 'กำลังศึกษา',
        ], $overrides);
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
