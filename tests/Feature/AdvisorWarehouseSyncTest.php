<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Middleware\AuthenticateJwt;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdvisorWarehouseSyncTest extends TestCase
{
    private const URL = '/api/students/advisor-dashboard/warehouse-sync';

    public function test_staff_can_request_an_update_and_poll_the_same_job(): void
    {
        config([
            'database.connections.advisor_dw.host' => 'warehouse.test',
            'advisor_warehouse.sync_url' => 'https://worker.test/education-sync',
            'advisor_warehouse.sync_token' => 'test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(['worker.test/education-sync' => Http::sequence()
            ->push(['status' => 'queued'], 202)
            ->push(['status' => 'running'], 202)
            ->push(['status' => 'completed'])]);
        $this->actingAsRole('teacher');

        $this->postJson(self::URL)->assertAccepted()->assertJsonPath('data.status', 'queued');
        $this->getJson(self::URL)->assertAccepted()->assertJsonPath('data.status', 'running');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertSame(['POST', 'GET', 'GET'], Http::recorded()->map(fn (array $exchange) => $exchange[0]->method())->all());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_student_cannot_trigger_update_and_unconfigured_staff_request_makes_no_remote_call(): void
    {
        config(['advisor_warehouse.sync_url' => null, 'advisor_warehouse.sync_token' => null]);
        Http::fake();

        $this->actingAsRole('student');
        $this->postJson(self::URL)->assertForbidden();

        $this->actingAsRole('teacher');
        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.status', 'not_configured');
        Http::assertNothingSent();
    }

    public function test_remote_authorization_failure_is_reported_as_unavailable(): void
    {
        config([
            'database.connections.advisor_dw.host' => 'warehouse.test',
            'advisor_warehouse.sync_url' => 'https://worker.test/education-sync',
            'advisor_warehouse.sync_token' => 'test-token',
        ]);
        Http::fake(['worker.test/education-sync' => Http::response([], 401)]);
        $this->actingAsRole('teacher');

        $this->postJson(self::URL)->assertServiceUnavailable()->assertJsonPath('code', 'ADVISOR_SYNC_UNAVAILABLE');
    }

    public function test_refresh_queues_and_publishes_education_rows_for_the_authorized_report(): void
    {
        config([
            'advisor_warehouse.sync_url' => null,
            'advisor_warehouse.sync_token' => null,
            'database.connections.advisor_dw' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'host' => 'warehouse.test'],
            'queue.default' => 'database',
        ]);
        (require database_path('migrations/2026_12_12_000003_create_jobs_table.php'))->up();
        Schema::create('student_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('status_name');
        });
        Schema::create('students', function (Blueprint $table): void {
            $table->id();
            $table->string('student_code');
            $table->integer('entry_year');
            $table->string('teacher_id');
            $table->integer('student_status_id');
            $table->softDeletes();
        });
        DB::table('student_statuses')->insert(['id' => 1, 'status_name' => Status::STUDYING]);
        DB::table('students')->insert([
            ['id' => 1, 'student_code' => '6900000001', 'entry_year' => 2569, 'teacher_id' => 'advisor', 'student_status_id' => 1],
            ['id' => 2, 'student_code' => '6900000002', 'entry_year' => 2569, 'teacher_id' => 'other', 'student_status_id' => 1],
        ]);

        $dw = DB::connection('advisor_dw');
        $dw->unprepared('CREATE TABLE advisor_education_sync (id INT PRIMARY KEY, status TEXT, run_id TEXT, updated_at TEXT, last_successful_sync_at TEXT);
            INSERT INTO advisor_education_sync (id, status) VALUES (1, \'idle\');
            CREATE TABLE advisor_education_students (student_code TEXT PRIMARY KEY, cohort_year INT, academic_year INT, plan_status TEXT, assessed INT, pending_courses TEXT);');

        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::disk('local')->put(StudentDataPaths::gradeAttempts(1), '[{"academic_year":2026,"semester_order":1}]');
        Storage::disk('local')->put(StudentDataPaths::enrollmentsNotPass(1), json_encode([
            ['course_code' => '02204171', 'course_name' => 'Course', 'grade_letter' => 'F, W', 'enrollment_type' => 'credit'],
            ['course_code' => '02204171', 'course_name' => 'Course', 'grade_letter' => 'F', 'enrollment_type' => 'credit'],
        ], JSON_THROW_ON_ERROR));
        $this->actingAsRole('teacher');

        $sourceStatus = '/api/students/advisor-dashboard/source-status/warehouse';
        $report = '/api/students/advisor-dashboard/v2/course-backlog';
        $this->getJson($sourceStatus)->assertJsonPath('data.status', 'awaiting_sync');
        $this->postJson(self::URL)->assertAccepted()->assertJsonPath('data.status', 'queued');
        $this->postJson(self::URL)->assertAccepted()->assertJsonPath('data.status', 'queued');
        $this->assertSame(1, DB::table('jobs')->count());
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->getJson($sourceStatus)->assertOk()->assertJsonPath('data.status', 'ready');
        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.enrolled', 1)
            ->assertJsonPath('data.plan_coverage', 1)
            ->assertJsonPath('data.academic_year', 2569)
            ->assertJsonPath('data.courses.0.f', 1)
            ->assertJsonPath('data.courses.0.w', 1)
            ->assertJsonPath('data.courses.0.people', 1);

        Storage::disk('local')->put(StudentDataPaths::enrollmentsNotPass(1), '[]');
        $this->postJson(self::URL)->assertAccepted();
        $this->getJson($report)->assertOk()->assertJsonPath('data.courses.0.people', 1);
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.students_by_plan_status.on_plan', 1)
            ->assertJsonPath('data.courses', []);
        Http::assertNothingSent();
    }

    private function actingAsRole(string $role): void
    {
        $this->app->instance(AuthenticateJwt::class, new class($role)
        {
            public function __construct(private string $role) {}

            public function handle($request, $next)
            {
                $request->attributes->set('jwt_claims', ['current_role' => $this->role, 'role' => [$this->role], 'nontri_id' => 'advisor']);

                return $next($request);
            }
        });
    }
}
