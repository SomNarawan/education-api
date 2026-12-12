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

    public function test_advisor_and_department_head_are_limited_to_their_education_roster(): void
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

    public function test_sources_distinguish_cmis_connection_and_a_warehouse_waiting_for_sync(): void
    {
        $url = '/api/students/advisor-dashboard/source-status/';
        config(['cmis.url' => null, 'database.connections.advisor_dw.host' => null]);
        $this->asStaff(['teacher'])->getJson($url.'warehouse')->assertOk()->assertJsonPath('data.status', 'not_configured');
        $this->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'not_configured');

        config(['cmis.url' => 'https://cmis.test']);
        Http::fake(['https://cmis.test/api/subject-prerequisites*' => Http::sequence()->push([])->pushStatus(503)]);
        $this->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->getJson($url.'cmis')->assertOk()->assertJsonPath('data.status', 'unavailable');

        $this->prepareReports();
        $this->getJson($url.'warehouse')->assertOk()->assertJsonPath('data.status', 'awaiting_sync');
        $db = DB::connection('advisor_dw');
        $db->unprepared('CREATE TABLE advisor_dashboard_sync_state (source VARCHAR(32), last_successful_sync_at TEXT)');
        $db->table('advisor_dashboard_sync_state')->insert(['source' => 'education', 'last_successful_sync_at' => '2026-12-12 14:00:00']);
        $this->getJson($url.'warehouse')->assertOk()->assertJsonPath('data.status', 'ready');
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
            INSERT INTO dim_student VALUES (1, '6600000001'), (2, '6600000002'), (3, '6600000003');
            CREATE TABLE dim_academic_term (term_key INT, academic_year INT, term_order INT);
            INSERT INTO dim_academic_term VALUES (1, 2566, 25661), (2, 2566, 25662);
            CREATE TABLE fact_student_term_snapshot (student_key INT, curriculum_key INT, term_key INT, plan_status VARCHAR(20));
            INSERT INTO fact_student_term_snapshot VALUES
              (1, 1, 1, 'on_plan'), (1, 1, 2, 'off_plan'), (2, 1, 2, 'on_plan'), (3, 1, 2, 'off_plan');
            CREATE TABLE fact_student_plan (curriculum_key INT, student_key INT, subject_code CHAR(8), cohort_year INT, is_on_plan INT, plan_course_status VARCHAR(20));
            INSERT INTO fact_student_plan VALUES
              (1, 1, '02204171', 66, 0, 'failed_or_w'), (1, 2, '02204171', 66, 0, 'not_registered'),
              (1, 3, '02204171', 66, 0, 'not_registered');
            CREATE TABLE dim_subject (subject_key INT, subject_code CHAR(8), subject_name_th VARCHAR(100), is_latest_version INT, subject_course_year INT);
            INSERT INTO dim_subject VALUES (1, '02204171', 'Older course', 0, 60), (2, '02204171', 'Current course', 1, 65);
            CREATE TABLE dim_grade (grade_key INT, grade_letter VARCHAR(2));
            INSERT INTO dim_grade VALUES (1, 'F'), (2, 'W');
            CREATE TABLE fact_student_course (student_key INT, subject_key INT, grade_key INT);
            INSERT INTO fact_student_course VALUES (1, 1, 1), (1, 2, 1), (1, 2, 2);
        ");
    }
}
