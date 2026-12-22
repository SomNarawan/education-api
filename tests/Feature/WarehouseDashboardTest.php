<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use App\Services\Students\Warehouse\WarehouseAdvisorHistoryService;
use App\Services\Students\Warehouse\WarehouseStudents;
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
        $this->mock(CmisApi::class)->shouldReceive('getCurriculums')->andReturn([
            ['id' => 4, 'code' => 'CUR-THAI', 'is_international' => false, 'revision_year' => 2022, 'department_name_th' => 'วิศวกรรมคอมพิวเตอร์'],
        ])->getMock()->shouldReceive('getCurriculumPlans')->with(4)->andReturn([['id' => 3]])
            ->getMock()->shouldReceive('getCurriculumCategories')->andReturn(['data' => []]);
        $this->seedMasterData();
        $this->insertDepartment(1, 1, ['th_name' => 'วิศวกรรมคอมพิวเตอร์']);

        // Education says something else on purpose: none of these figures may show up.
        $this->studentId = $this->insertStudent(['student_code' => '6600000001', 'teacher_id' => 'someone-else',
            'teacher_full_name' => 'Education Advisor', 'gpax' => 4.00, 'study_year' => 1, 'entry_year' => 2023]);

        $this->warehouse();
        // The warehouse has no CMIS subject ids: the prerequisite column takes them from the plan.
        Storage::disk('local')->put('data/study_plans/3/courses.json', json_encode(['curriculum_plan_id' => 3, 'data' => [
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
        $this->assertSame(1, $terms['2023-1']['on_plan']);
        $this->assertSame(1, $terms['2023-1']['registry_counts']['graduated']);
        $this->assertSame(2, $terms['2023-1']['result_count']);
        $this->assertSame(1, $terms['2024-1']['off_plan']);

        $students = $this->data(self::URL.'/history/2024/1', 'advisor-one')['students'];
        $this->assertSame([$this->studentId], array_column($students, 'id'));
        $this->assertSame('off_plan', $students[0]['plan_status']);
        $this->assertEquals(2.0, $students[0]['gpax']);
    }

    public function test_both_dashboards_use_the_selected_term_registry_even_without_course_results(): void
    {
        $db = DB::connection('advisor_dw');
        $db->table('dim_student')->insert([
            ['student_key' => 3, 'student_code' => '6600000003', 'first_name' => 'A', 'last_name' => 'Student', 'admission_year' => 2566],
            ['student_key' => 4, 'student_code' => '6600000004', 'first_name' => 'B', 'last_name' => 'Student', 'admission_year' => 2566],
        ]);
        $db->table('fact_student_admissions')->insert([
            ['curriculum_key' => 1, 'student_key' => 3, 'department_key' => 1, 'tcas_key' => null],
            ['curriculum_key' => 1, 'student_key' => 4, 'department_key' => 1, 'tcas_key' => null],
        ]);
        $db->table('fact_student_term_snapshot')->insert([
            ['student_key' => 3, 'term_key' => 25661, 'advisor_key' => 1, 'study_year_level' => 1, 'registry_status' => 'enrolled', 'plan_status' => 'on_plan', 'gpax_cumulative' => 3.7, 'grade_tier' => 'honors'],
            ['student_key' => 3, 'term_key' => 25671, 'advisor_key' => 1, 'study_year_level' => 2, 'registry_status' => 'terminated', 'plan_status' => 'n_a', 'gpax_cumulative' => 1.5, 'grade_tier' => 'critical'],
            ['student_key' => 4, 'term_key' => 25661, 'advisor_key' => 1, 'study_year_level' => 1, 'registry_status' => 'terminated', 'plan_status' => 'n_a', 'gpax_cumulative' => null, 'grade_tier' => 'unknown'],
        ]);

        $history = $this->data(self::URL.'/history', 'advisor-one');
        $term = $history['academic_terms'][0];
        $this->assertSame(['enrolled' => 2, 'graduated' => 1, 'terminated' => 1, 'resigned' => 0, 'leave' => 0, 'unknown' => 0], $term['registry_counts']);
        $this->assertSame(2, $term['result_count']);
        $this->assertSame(2, $term['on_plan']);
        $this->assertSame(1, $term['no_result_count']);

        $students = collect($this->data(self::URL.'/history/2023/1', 'advisor-one')['students'])->keyBy('student_code');
        $this->assertSame('graduated', $students['6600000002']['registry_status']);
        $this->assertNull($students['6600000002']['plan_status']);
        $this->assertSame('enrolled', $students['6600000003']['registry_status']);
        $this->assertFalse($students['6600000003']['has_result']);
        $this->assertEquals(3.7, $students['6600000003']['gpax']);
        $this->assertSame('terminated', $students['6600000004']['registry_status']);
        $missing = $this->data(self::URL.'/history/2023/1/missing', 'advisor-one')['students'];
        $this->assertSame(['6600000003'], array_column($missing, 'student_code'));
        $this->assertSame([], $missing[0]['pending_courses']);

        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $query = '?academic_year=2023&semester=1';
        $overview = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.$query)->assertOk()->json('data');
        $this->assertTrue($overview['registry_at_term']);
        $this->assertSame(['all' => 4, 'studying' => 2, 'graduated' => 1, 'retired' => 1, 'other' => 0], $overview['totals']);
        $this->assertSame(2, $overview['advisor_breakdown'][0]['studying']);
        $this->assertSame(1, $overview['studying_gpax']['range_3_25_4_00']);
        $this->assertSame(1, $overview['graduated_gpax']['range_3_25_4_00']);
        $gpax = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'/gpax/range_3_25_4_00'.$query)->assertOk()->json('data.students');
        $this->assertSame(['6600000003'], array_column($gpax, 'student_code'));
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

    public function test_graduate_gpax_chart_includes_alumni_through_the_selected_term(): void
    {
        $db = DB::connection('advisor_dw');
        $db->table('dim_academic_term')->insert(['term_key' => 25681, 'academic_year' => 2568, 'semester' => 1,
            'semester_name' => 'ภาคต้น', 'term_order' => 25681]);
        $db->table('fact_student_term_snapshot')->insert(['student_key' => 1, 'term_key' => 25681, 'advisor_key' => 1,
            'study_year_level' => 3, 'registry_status' => 'graduated', 'plan_status' => 'n_a', 'gpax_cumulative' => 2.5]);

        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $earlier = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'?academic_year=2024&semester=1&curriculum_id=1')->assertOk()->json('data');
        $this->assertSame(0, $earlier['totals']['graduated']);
        $this->assertSame(1, $earlier['graduated_gpax_through_term']['total']);
        $this->assertSame(1, $earlier['graduated_gpax_through_term']['by_entry_year'][0]['graduated_gpax']['range_3_25_4_00']);
        $this->assertSame(0, $earlier['graduated_gpax_through_term']['by_entry_year'][0]['graduated_gpax']['range_2_00_3_24']);

        $later = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'?academic_year=2025&semester=1&curriculum_id=1')->assertOk()->json('data');
        $this->assertSame(1, $later['totals']['graduated']);
        $this->assertSame(2, $later['graduated_gpax_through_term']['total']);
        $this->assertSame(1, $later['graduated_gpax_through_term']['by_entry_year'][0]['graduated_gpax']['range_2_00_3_24']);
    }

    public function test_v12_units_and_plan_terms_are_used_by_both_dashboards(): void
    {
        $db = DB::connection('advisor_dw');
        $db->unprepared("
            UPDATE fact_student_plan SET planned_term_key = 25671, is_on_plan = 0 WHERE subject_code = '02204172';
            INSERT INTO dim_academic_term VALUES (25673, 2567, 3, 'ภาคฤดูร้อน', 25673);
            INSERT INTO dim_subject VALUES (3, '02204173', 'Training', 0, 1), (4, '02204174', 'Future', 3, 1);
            INSERT INTO fact_student_course VALUES (1, 2, 25671, 1, 3, 4, 'audit', 'credits');
            INSERT INTO fact_student_course VALUES (1, 3, 25671, 1, 120, 4, 'credit', 'hours');
            INSERT INTO fact_student_plan VALUES (1, '02204173', 2, 1, 25671, 'hours', 0, 'failed_or_w', 1);
            INSERT INTO fact_student_plan VALUES (1, '02204174', 1, 1, 25673, 'credits', 0, 'not_registered', 1);
        ");

        $advisor = $this->data(self::URL, 'advisor-one')['off_plan_students'][0];
        $pending = collect($advisor['pending_courses'])->keyBy('course_code');
        $this->assertSame(['02204172', '02204173'], $pending->keys()->all());
        $this->assertSame('F', $pending['02204172']['grade_letter']);
        $this->assertSame('hours', $pending['02204173']['credit_unit']);
        $this->assertSame('hour', $pending['02204173']['enrollment_type']);
        $this->assertNull($pending['02204173']['credit']);
        $this->assertEquals(3, $advisor['pending_credits']);

        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $department = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL)->assertOk()->json('data.off_plan_students.0');
        $this->assertSame($advisor['pending_courses'], $department['pending_courses']);

        $attempts = app(WarehouseStudents::class)->attempts($this->studentId);
        $nonCredit = collect($attempts)->whereIn('enrollment_type', ['audit', 'hour']);
        $this->assertCount(2, $nonCredit);
        $this->assertSame([null, null], $nonCredit->pluck('grade_point')->all());
    }

    public function test_v12_calendar_and_source_plan_use_cmis_identifiers(): void
    {
        $db = DB::connection('advisor_dw');
        $db->unprepared("
            UPDATE dim_curriculum SET curriculum_code = 'CUR-INTER';
            UPDATE map_source_course SET source_course_id = 501;
            INSERT INTO dim_academic_term VALUES (25673, 2567, 3, 'ภาคฤดูร้อน', 25673);
            INSERT INTO fact_student_term_snapshot (student_key, term_key, advisor_key, study_year_level, registry_status, plan_status, gpax_cumulative) VALUES (1, 25673, 1, 2, 'leave', 'n_a', 2.0);
        ");
        $this->mock(CmisApi::class)->shouldReceive('getCurriculums')->andReturn([
            ['id' => 800, 'code' => 'CUR-INTER', 'is_international' => true],
        ])->getMock()->shouldReceive('getCurriculumPlans')->with(800)->andReturn([['id' => 501]])
            ->getMock()->shouldReceive('getCurriculumPlanCourses')->with(501)->andReturn([['curriculum_plan_id' => 501, 'data' => []]])
            ->getMock()->shouldReceive('getCurriculumCategories')->andReturn(['data' => []]);

        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $options = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'/options')->assertOk()->json('data');
        $this->assertSame('international', $options['curricula'][0]['calendar']);
        $overview = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'?calendar=international&academic_year=2024&semester=3')->assertOk()->json('data');
        $this->assertSame(['all' => 1, 'studying' => 0, 'graduated' => 0, 'retired' => 0, 'other' => 1], $overview['totals']);
        $this->assertSame(501, app(WarehouseStudents::class)->findByCode('6600000002')->study_plan_id);
    }

    public function test_v12_in_progress_registration_is_not_a_published_grade_result(): void
    {
        DB::connection('advisor_dw')->unprepared("
            INSERT INTO dim_grade VALUES (99, '?', 0, 0, 0);
            INSERT INTO dim_academic_term VALUES (25672, 2567, 2, 'ภาคปลาย', 25672);
            INSERT INTO fact_student_term_snapshot (student_key, term_key, advisor_key, study_year_level, registry_status, plan_status, gpax_cumulative) VALUES (1, 25672, 1, 2, 'enrolled', 'on_plan', 2.0);
            INSERT INTO fact_student_course VALUES (1, 1, 25672, 99, 3, NULL, 'credit', 'credits');
        ");

        $data = $this->data(self::URL.'/history/2024/2', 'advisor-one')['students'];
        $this->assertFalse($data[0]['has_result']);
        $history = app(WarehouseAdvisorHistoryService::class);
        $this->assertFalse($history->hasResultIn($this->studentId, 2024, 2));
        $this->assertSame(1, $history->latestTermOf($this->studentId)['semester_order']);
    }

    public function test_v12_historical_advisor_risk_tier_and_study_year_use_snapshots(): void
    {
        DB::connection('advisor_dw')->unprepared("
            INSERT INTO dim_advisor VALUES (2, 'advisor-two', 'Other Advisor');
            UPDATE fact_student_term_snapshot SET advisor_key=2 WHERE student_key=1 AND term_key=25671;
            INSERT INTO dim_grade VALUES (99, '?', 0, 0, 0);
            INSERT INTO dim_academic_term VALUES (25701, 2570, 1, 'ภาคต้น', 25701), (25703, 2570, 3, 'ภาคฤดูร้อน', 25703);
            INSERT INTO fact_student_term_snapshot (student_key,term_key,advisor_key,study_year_level,registry_status,plan_status,gpax_cumulative,grade_tier,is_at_risk)
            VALUES (1,25701,2,5,'enrolled','off_plan',3.8,'warning',1), (1,25703,2,5,'enrolled','off_plan',3.8,'warning',1);
            INSERT INTO fact_student_course VALUES (1,1,25701,3,3,3.0,'credit','credits'), (1,1,25703,99,3,NULL,'credit','credits');
        ");

        $past = $this->data(self::URL.'/history/2023/1', 'advisor-one')['students'];
        $this->assertContains($this->studentId, array_column($past, 'id'));
        $this->assertSame([], $this->data(self::URL.'/history/2024/1', 'advisor-one')['students']);
        $now = $this->data(self::URL, 'advisor-two');
        $this->assertSame(1, $now['studying_gpax']['range_3_25_4_00']);
        $this->assertSame(0, $now['studying_gpax']['range_1_75_1_99']);
        $this->assertSame(2027, $now['gpax_latest_result_term']['academic_year']);
        $this->assertSame(1, $now['gpax_latest_result_term']['semester_order']);
        $this->assertSame(3, $now['gpax_reference_term']['semester_order']);
        $this->assertSame(['at_risk', 'over_duration'], $now['off_plan_students'][0]['follow_up_reasons']);
        $this->assertSame(1, count($this->data(self::URL.'/gpax/range_3_25_4_00', 'advisor-two')['students']));
        $this->assertSame(1, count($this->data(self::URL.'/gpax/warning', 'advisor-two')['students']));
        $headers = $this->headers(['teacher', 'department_head'], 'head', 1);
        $query = '?academic_year=2027&semester=3&teacher_id=advisor-two';
        $selected = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.$query)->assertOk()->json('data');
        $this->assertSame(1, $selected['studying_gpax']['range_3_25_4_00']);
        $this->assertSame(1, $selected['gpax_latest_result_term']['semester_order']);
        $this->assertSame(3, $selected['gpax_reference_term']['semester_order']);
        $selectedGpax = $this->withHeaders($headers)->getJson(self::DEPARTMENT_URL.'/gpax/range_3_25_4_00'.$query)->assertOk()->json('data.students');
        $this->assertSame(1, $selectedGpax[0]['latest_result_term']['semester_order']);
        $history = $this->data(self::URL.'/history', 'advisor-two');
        $this->assertContains(5, array_column($history['gpa_by_study_year'], 'study_year'));
        $this->assertSame(1, $history['academic_terms'][array_key_last($history['academic_terms'])]['no_result_count']);
        $this->assertSame(1, count($this->data(self::URL.'/history/2027/3/missing', 'advisor-two')['students']));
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
            CREATE TABLE dim_curriculum (curriculum_key INTEGER PRIMARY KEY, curriculum_name_th TEXT, curriculum_year INT, duration_years INT, department_key INT, curriculum_code TEXT);
            INSERT INTO dim_curriculum VALUES (1, 'หลักสูตรวิศวกรรมคอมพิวเตอร์', 2565, 4, 1, 'CUR-THAI');
            CREATE TABLE map_source_course (source_course_id INT PRIMARY KEY, curriculum_key INT);
            INSERT INTO map_source_course VALUES (3, 1);
            CREATE TABLE dim_grade (grade_key INTEGER PRIMARY KEY, grade_letter TEXT, counts_in_gpa INT, is_pass INT, is_withdrawn INT);
            INSERT INTO dim_grade VALUES (1, 'A', 1, 1, 0), (3, 'B', 1, 1, 0), (8, 'F', 1, 0, 0);
            CREATE TABLE dim_student (student_key INTEGER PRIMARY KEY, student_code TEXT, first_name TEXT, last_name TEXT, admission_year INT);
            INSERT INTO dim_student VALUES (1, '6600000001', 'สมชาย', 'ใจดี', 2566), (2, '6600000002', 'สมหญิง', 'เรียนจบ', 2566);
            CREATE TABLE dim_advisor (advisor_key INTEGER PRIMARY KEY, advisor_code TEXT, full_name_th TEXT);
            INSERT INTO dim_advisor VALUES (1, 'advisor-one', 'อาจารย์ ดีดับบลิว');
            CREATE TABLE dim_tcas_channel (tcas_key INTEGER PRIMARY KEY, round_name TEXT);
            INSERT INTO dim_tcas_channel VALUES (1, 'รอบที่ 1 Portfolio');
            CREATE TABLE dim_academic_term (term_key INTEGER PRIMARY KEY, academic_year INT, semester INT, semester_name TEXT, term_order INT);
            INSERT INTO dim_academic_term VALUES (25661, 2566, 1, 'ภาคต้น', 25661), (25671, 2567, 1, 'ภาคต้น', 25671);
            CREATE TABLE dim_subject (subject_key INTEGER PRIMARY KEY, subject_code TEXT, subject_name_th TEXT, credit INT, is_latest_version INT);
            INSERT INTO dim_subject VALUES (1, '02204171', 'Programming', 3, 1), (2, '02204172', 'Data Structures', 3, 1);
            CREATE TABLE fact_student_admissions (curriculum_key INT, student_key INT, department_key INT, tcas_key INT);
            INSERT INTO fact_student_admissions VALUES (1, 1, 1, 1), (1, 2, 1, NULL);
            CREATE TABLE fact_student_course (student_key INT, subject_key INT, term_key INT, grade_key INT, credit_registered INT, grade_point REAL, enrollment_type TEXT, credit_unit TEXT);
            INSERT INTO fact_student_course VALUES (1, 1, 25661, 3, 3, 3.0, 'credit', 'credits'), (1, 2, 25671, 8, 3, 0.0, 'credit', 'credits'), (1, 1, 25671, 3, 3, 3.0, 'credit', 'credits'), (2, 1, 25661, 1, 3, 4.0, 'credit', 'credits');
            CREATE TABLE fact_student_term_snapshot (student_key INT, term_key INT, advisor_key INT, study_year_level INT, registry_status TEXT, plan_status TEXT, gpax_cumulative REAL, curriculum_key INT DEFAULT 1, department_key INT DEFAULT 1, tcas_key INT, grade_tier TEXT DEFAULT 'normal', is_at_risk INT DEFAULT 0);
            INSERT INTO fact_student_term_snapshot (student_key,term_key,advisor_key,study_year_level,registry_status,plan_status,gpax_cumulative,grade_tier) VALUES
              (1, 25661, 1, 1, 'enrolled', 'on_plan', 3.0, 'normal'), (1, 25671, 1, 2, 'enrolled', 'off_plan', 2.0, 'normal'), (2, 25661, 1, 1, 'graduated', 'on_plan', 4.0, 'honors');
            CREATE TABLE fact_student_plan (student_key INT, subject_code TEXT, planned_year INT, planned_semester INT, planned_term_key INT, credit_unit TEXT, is_on_plan INT, plan_course_status TEXT, curriculum_key INT);
            INSERT INTO fact_student_plan VALUES (1, '02204171', 1, 1, 25661, 'credits', 1, 'passed', 1), (1, '02204172', 2, 1, 25671, 'credits', 0, 'failed_or_w', 1), (2, '02204171', 1, 1, 25661, 'credits', 1, 'passed', 1);
        ");

        return $db;
    }
}
