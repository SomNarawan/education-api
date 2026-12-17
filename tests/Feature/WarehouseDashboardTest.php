<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/** The advisor and department dashboards read student_dw, not the records of Education. */
class WarehouseDashboardTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const URL = 'http://localhost/api/students/advisor-summary';

    private const DEPARTMENT_URL = 'http://localhost/api/students/department-dashboard';

    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true, 'mock_login.enabled' => true,
            'database.connections.advisor_dw' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'host' => 'configured-for-test']]);
        $this->mock(CmisApi::class)->shouldReceive('getCurriculums')->andReturn([]);
        $this->seedMasterData();
        $this->insertDepartment(1, 1, ['th_name' => 'วิศวกรรมคอมพิวเตอร์']);

        // Education says something else on purpose: none of these figures may show up.
        $this->studentId = $this->insertStudent(['student_code' => '6600000001', 'teacher_id' => 'someone-else',
            'teacher_full_name' => 'Education Advisor', 'gpax' => 4.00, 'study_year' => 1, 'entry_year' => 2023]);

        $this->warehouse();
        // The warehouse has no CMIS subject ids: the prerequisite column takes them from the plan.
        Storage::disk('local')->put('data/study_plan/6600000001.json', json_encode(['curriculum_plan_id' => 3, 'data' => [
            ['course_code' => '02204172', 'subject_id' => 77, 'subject_version' => 1, 'plan_study_year' => 2, 'plan_semester_order' => 1],
        ]], JSON_THROW_ON_ERROR));
    }

    public function test_the_advisor_overview_counts_the_advisees_of_the_warehouse(): void
    {
        $data = $this->data(self::URL, 'advisor-one');

        $this->assertSame('อาจารย์ ดีดับบลิว', $data['teacher_full_name']);
        $this->assertSame(['all' => 2, 'studying' => 1, 'graduated' => 1, 'retired' => 0, 'other' => 0], $data['totals']);
        $this->assertSame(1, $data['plan_status']['off_plan']);
        $student = $data['off_plan_students'][0];
        $this->assertSame($this->studentId, $student['id']); // the Education id, so the page can open the student
        $this->assertSame('สมชาย ใจดี', $student['full_name_th']);
        $this->assertEquals(2.0, $student['current_gpax']);
        $this->assertSame(2, $student['study_year']);
        $this->assertSame(['02204172'], array_column($student['pending_courses'], 'course_code'));
        $this->assertSame('Data Structures', $student['pending_courses'][0]['course_name']);
        $this->assertSame('F', $student['pending_courses'][0]['grade_letter']);
        $this->assertSame(2567, $student['pending_courses'][0]['semester_year_be']);
        $this->assertSame(77, $student['pending_courses'][0]['subject_id']);
    }

    public function test_the_history_and_the_students_of_a_term_come_from_the_snapshots(): void
    {
        $history = $this->data(self::URL.'/history', 'advisor-one');
        $terms = collect($history['academic_terms'])->keyBy(fn (array $term) => $term['academic_year'].'-'.$term['semester_order']);

        $this->assertSame(['2023-1', '2024-1'], $terms->keys()->all());
        $this->assertSame(2, $terms['2023-1']['on_plan']);
        $this->assertSame(1, $terms['2024-1']['off_plan']);

        $students = $this->data(self::URL.'/history/2024/1', 'advisor-one')['students'];
        $this->assertSame([$this->studentId], array_column($students, 'id'));
        $this->assertSame('off_plan', $students[0]['plan_status']);
        $this->assertEquals(2.0, $students[0]['gpax']);
    }

    public function test_the_department_dashboard_reads_the_warehouse_too(): void
    {
        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);

        $options = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'/options')->assertOk()->json('data');
        $this->assertSame([['id' => 1, 'name' => 'วิศวกรรมคอมพิวเตอร์', 'revision_year' => 2022, 'calendar' => 'thai']], $options['curricula']);

        $overview = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'?curriculum_id=1')->assertOk()->json('data');
        $this->assertSame(2, $overview['totals']['all']);
        $this->assertSame([['teacher_id' => 'advisor-one', 'teacher_full_name' => 'อาจารย์ ดีดับบลิว', 'student_count' => 2]], $overview['advisors']);
        $this->assertSame('อาจารย์ ดีดับบลิว', $overview['off_plan_students'][0]['advisor_name']);
    }

    public function test_the_pages_are_empty_rather_than_broken_without_a_warehouse(): void
    {
        config(['database.connections.advisor_dw.host' => '']);

        $this->assertSame(0, $this->data(self::URL, 'advisor-one')['totals']['all']);
        $this->assertSame([], $this->data(self::URL.'/history', 'advisor-one')['academic_terms']);
        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $this->assertSame([], $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'/options')->assertOk()->json('data.curricula'));
        $this->assertSame([], $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL)->assertOk()->json('data.advisors'));
    }

    public function test_a_warehouse_that_cannot_be_reached_is_reported_without_database_details(): void
    {
        DB::purge('advisor_dw');
        config(['database.connections.advisor_dw.database' => storage_path('no-such-warehouse.sqlite')]);

        $this->withHeaders($this->headers(['teacher'], 'advisor-one'))->getJson(self::URL)
            ->assertStatus(503)
            ->assertJsonPath('message', 'เชื่อมต่อฐานข้อมูล student_dw ไม่ได้ กรุณาลองใหม่ภายหลัง');
    }

    public function test_the_department_is_matched_by_its_number_not_by_its_name(): void
    {
        DB::connection('advisor_dw')->table('dim_department')->where('department_key', 1)->update(['department_name_th' => 'ภาควิชาสะกดอีกแบบ']);

        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);

        $this->assertSame(2, $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL)->assertOk()->json('data.totals.all'));
    }

    private function data(string $url, string $teacher): array
    {
        return $this->withHeaders($this->headers(['teacher'], $teacher))->getJson($url)->assertOk()->json('data');
    }

    private function headers(array $roles, string $nontriId, ?int $departmentId = null): array
    {
        return ['Authorization' => 'Bearer '.app(JwtIssuer::class)->issue(array_filter([
            'role' => $roles, 'current_role' => 'teacher', 'nontri_id' => $nontriId, 'department_id' => $departmentId,
            'name' => 'Tester', 'iat' => time(), 'exp' => time() + 3600,
        ]))];
    }

    private function warehouse(): ConnectionInterface
    {
        $db = DB::connection('advisor_dw');
        $db->unprepared("
            CREATE TABLE dim_department (department_key INTEGER PRIMARY KEY, department_code TEXT, department_name_th TEXT);
            INSERT INTO dim_department VALUES (1, 'E29', 'วิศวกรรมคอมพิวเตอร์');
            CREATE TABLE dim_curriculum (curriculum_key INTEGER PRIMARY KEY, curriculum_name_th TEXT, curriculum_year INT, duration_years INT, department_key INT);
            INSERT INTO dim_curriculum VALUES (1, 'หลักสูตรวิศวกรรมคอมพิวเตอร์', 2565, 4, 1);
            CREATE TABLE dim_grade (grade_key INTEGER PRIMARY KEY, grade_letter TEXT, counts_in_gpa INT);
            INSERT INTO dim_grade VALUES (1, 'A', 1), (3, 'B', 1), (8, 'F', 1);
            CREATE TABLE dim_student (student_key INTEGER PRIMARY KEY, student_code TEXT, first_name TEXT, last_name TEXT, admission_year INT);
            INSERT INTO dim_student VALUES (1, '6600000001', 'สมชาย', 'ใจดี', 2566), (2, '6600000002', 'สมหญิง', 'เรียนจบ', 2566);
            CREATE TABLE dim_advisor (advisor_key INTEGER PRIMARY KEY, advisor_code TEXT, full_name_th TEXT);
            INSERT INTO dim_advisor VALUES (1, 'advisor-one', 'อาจารย์ ดีดับบลิว');
            CREATE TABLE dim_tcas_channel (tcas_key INTEGER PRIMARY KEY, round_name TEXT);
            INSERT INTO dim_tcas_channel VALUES (1, 'รอบที่ 1 Portfolio');
            CREATE TABLE dim_academic_term (term_key INTEGER PRIMARY KEY, academic_year INT, semester INT, semester_name TEXT, term_order INT);
            INSERT INTO dim_academic_term VALUES (1, 2566, 1, 'ภาคต้น', 25661), (2, 2567, 1, 'ภาคต้น', 25671);
            CREATE TABLE dim_subject (subject_key INTEGER PRIMARY KEY, subject_code TEXT, subject_name_th TEXT, credit INT, is_latest_version INT);
            INSERT INTO dim_subject VALUES (1, '02204171', 'Programming', 3, 1), (2, '02204172', 'Data Structures', 3, 1);
            CREATE TABLE fact_student_admissions (curriculum_key INT, student_key INT, department_key INT, tcas_key INT);
            INSERT INTO fact_student_admissions VALUES (1, 1, 1, 1), (1, 2, 1, NULL);
            CREATE TABLE fact_student_course (student_key INT, subject_key INT, term_key INT, grade_key INT, credit_registered INT, grade_point REAL);
            INSERT INTO fact_student_course VALUES (1, 1, 1, 3, 3, 3.0), (1, 2, 2, 8, 3, 0.0), (1, 1, 2, 3, 3, 3.0), (2, 1, 1, 1, 3, 4.0);
            CREATE TABLE fact_student_term_snapshot (student_key INT, term_key INT, advisor_key INT, study_year_level INT, registry_status TEXT, plan_status TEXT, gpax_cumulative REAL);
            INSERT INTO fact_student_term_snapshot VALUES
              (1, 1, 1, 1, 'enrolled', 'on_plan', 3.0), (1, 2, 1, 2, 'enrolled', 'off_plan', 2.0), (2, 1, 1, 1, 'graduated', 'on_plan', 4.0);
            CREATE TABLE fact_student_plan (student_key INT, subject_code TEXT, planned_year INT, planned_semester INT);
            INSERT INTO fact_student_plan VALUES (1, '02204171', 1, 1), (1, '02204172', 2, 1), (2, '02204171', 1, 1);
        ");

        return $db;
    }
}
