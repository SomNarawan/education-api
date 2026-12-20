<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Middleware\AuthenticateJwt;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdvisorDashboardWarehouseTest extends TestCase
{
    private const BACKLOG = '/api/students/advisor-dashboard/v2/course-backlog';

    public function test_advisor_and_department_head_are_limited_to_their_warehouse_roster(): void
    {
        $this->prepareReports();
        $this->asStaff(['teacher'])->getJson(self::BACKLOG)
            ->assertOk()
            ->assertJsonPath('data.enrolled', 1)
            ->assertJsonPath('data.students_by_plan_status.off_plan', 1)
            ->assertJsonPath('data.courses.0.subject_name', 'Current course')
            ->assertJsonPath('data.courses.0.f', 1)
            ->assertJsonPath('data.courses.0.w', 1)
            ->assertJsonPath('data.courses.0.people', 1);

        $this->asStaff(['teacher'])->getJson(self::BACKLOG.'?scope=department')->assertForbidden();

        $this->asStaff(['teacher', 'department_head'])
            ->getJson(self::BACKLOG.'?scope=department&department_id=2&teacher_id=another')
            ->assertOk()
            ->assertJsonPath('data.enrolled', 3)
            ->assertJsonPath('data.plan_coverage', 2)
            ->assertJsonPath('data.students_by_plan_status.off_plan', 1)
            ->assertJsonPath('data.students_by_plan_status.on_plan', 1)
            ->assertJsonPath('data.students_by_plan_status.unknown', 1)
            ->assertJsonPath('data.courses.0.n', 1)
            ->assertJsonPath('data.courses.0.people', 2);
    }

    public function test_prerequisites_uses_the_cmis_subject_version_ids(): void
    {
        config(['cmis.url' => 'https://cmis.test']);
        Http::fake(['https://cmis.test/api/subject-prerequisites*' => Http::response([
            ['subject_id' => 11, 'subject_version' => 2, 'prerequisites' => []],
        ])]);

        $this->asStaff(['teacher'])->postJson('/api/students/advisor-dashboard/prerequisites', ['subject_ids' => [11, 12]])
            ->assertOk()->assertJsonPath('data.0.subject_id', 11);
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'subject_ids=11,12'));
    }

    public function test_v12_backlog_excludes_audit_and_attempts_with_different_units(): void
    {
        $this->prepareReports();
        DB::connection('advisor_dw')->unprepared("
            UPDATE fact_student_course SET enrollment_type = 'audit' WHERE grade_key = 1;
            UPDATE fact_student_course SET credit_unit = 'hours' WHERE grade_key = 2;
            UPDATE fact_student_plan SET plan_course_status = 'not_registered' WHERE student_key = 1;
        ");

        $this->asStaff(['teacher'])->getJson(self::BACKLOG)->assertOk()
            ->assertJsonPath('data.courses.0.f', 0)
            ->assertJsonPath('data.courses.0.w', 0)
            ->assertJsonPath('data.courses.0.n', 1);
    }

    public function test_prerequisite_endpoint_reports_unavailable_even_with_an_old_snapshot(): void
    {
        config(['cmis.url' => 'https://cmis.test']);
        Storage::fake('local');
        Storage::disk('local')->put('data/advisor_dashboard/subject_prerequisites.json', json_encode([
            'snapshot_date' => '2026-11-10',
            'subjects' => [['subject_id' => 1045, 'prerequisites' => []]],
        ], JSON_THROW_ON_ERROR));
        Http::fake(['https://cmis.test/api/subject-prerequisites*' => Http::response([], 503)]);

        $this->asStaff(['teacher'])->postJson('/api/students/advisor-dashboard/prerequisites', ['subject_ids' => [1045]])
            ->assertServiceUnavailable()->assertJsonPath('code', 'CMIS_UNAVAILABLE');
    }

    public function test_source_status_reports_the_cmis_connection_and_nothing_else(): void
    {
        $url = '/api/students/advisor-dashboard/source-status/';
        config(['cmis.url' => null]);
        $this->asStaff(['teacher'])->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'not_configured');

        config(['cmis.url' => 'https://cmis.test']);
        Http::fake(['https://cmis.test/api/subject-prerequisites*' => Http::sequence()->push([])->pushStatus(503)]);
        $this->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'unavailable');

        $this->getJson($url.'warehouse')->assertNotFound();
    }

    private function asStaff(array $roles): self
    {
        $this->app->instance(AuthenticateJwt::class, new class($roles)
        {
            public function __construct(private array $roles) {}

            public function handle($request, $next)
            {
                $request->attributes->set('jwt_claims', [
                    'current_role' => 'teacher', 'role' => $this->roles,
                    'nontri_id' => 'advisor-one', 'department_id' => 1,
                ]);

                return $next($request);
            }
        });

        return $this;
    }

    private function prepareReports(): void
    {
        Schema::create('student_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('status_name');
        });
        Schema::create('students', function (Blueprint $table): void {
            $table->id();
            $table->string('student_code');
            $table->string('teacher_id');
            $table->integer('system_department_id');
            $table->integer('student_status_id');
            $table->softDeletes();
        });
        DB::table('student_statuses')->insert(['id' => 1, 'status_name' => Status::STUDYING]);
        DB::table('students')->insert([
            ['student_code' => '6600000001', 'teacher_id' => 'advisor-one', 'system_department_id' => 1, 'student_status_id' => 1],
            ['student_code' => '6600000002', 'teacher_id' => 'advisor-two', 'system_department_id' => 1, 'student_status_id' => 1],
            ['student_code' => '6600000003', 'teacher_id' => 'another', 'system_department_id' => 2, 'student_status_id' => 1],
            ['student_code' => '6600000004', 'teacher_id' => 'advisor-two', 'system_department_id' => 1, 'student_status_id' => 1],
        ]);

        config(['database.connections.advisor_dw' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $db = DB::connection('advisor_dw');
        config(['database.connections.advisor_dw.host' => 'configured-for-test']);

        $db->unprepared("
            CREATE TABLE dim_student (student_key INT, student_code VARCHAR(10));
            INSERT INTO dim_student VALUES (1, '6600000001'), (2, '6600000002'), (3, '6600000003'), (4, '6600000004');
            CREATE TABLE dim_advisor (advisor_key INT, advisor_code VARCHAR(50));
            INSERT INTO dim_advisor VALUES (1, 'advisor-one'), (2, 'advisor-two'), (3, 'another');
            CREATE TABLE dim_academic_term (term_key INT, academic_year INT, term_order INT);
            INSERT INTO dim_academic_term VALUES (25661, 2566, 25661), (25662, 2566, 25662);
            CREATE TABLE fact_student_term_snapshot (student_key INT, curriculum_key INT, term_key INT, plan_status VARCHAR(20), registry_status TEXT, advisor_key INT, department_key INT);
            INSERT INTO fact_student_term_snapshot VALUES
              (1, 1, 25661, 'on_plan', 'enrolled', 1, 1), (1, 1, 25662, 'off_plan', 'enrolled', 1, 1), (2, 1, 25662, 'on_plan', 'enrolled', 2, 1), (3, 1, 25662, 'off_plan', 'enrolled', 3, 2), (4, 1, 25662, 'n_a', 'enrolled', 2, 1);
            CREATE TABLE fact_student_plan (curriculum_key INT, student_key INT, subject_code CHAR(8), cohort_year INT, is_on_plan INT, plan_course_status VARCHAR(20), credit_unit TEXT);
            INSERT INTO fact_student_plan VALUES
              (1, 1, '02204171', 66, 0, 'failed_or_w', 'credits'), (1, 2, '02204171', 66, 0, 'not_registered', 'credits'),
              (1, 3, '02204171', 66, 0, 'not_registered', 'credits');
            CREATE TABLE dim_subject (subject_key INT, subject_code CHAR(8), subject_name_th VARCHAR(100), is_latest_version INT, subject_course_year INT);
            INSERT INTO dim_subject VALUES (1, '02204171', 'Older course', 0, 60), (2, '02204171', 'Current course', 1, 65);
            CREATE TABLE dim_grade (grade_key INT, grade_letter VARCHAR(2), is_pass INT, is_withdrawn INT);
            INSERT INTO dim_grade VALUES (1, 'F', 0, 0), (2, 'W', 0, 1);
            CREATE TABLE fact_student_course (student_key INT, subject_key INT, grade_key INT, enrollment_type TEXT, credit_unit TEXT);
            INSERT INTO fact_student_course VALUES (1, 1, 1, 'credit', 'credits'), (1, 2, 1, 'credit', 'credits'), (1, 2, 2, 'credit', 'credits');
        ");
    }
}
