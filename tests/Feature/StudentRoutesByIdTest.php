<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * The student data routes take the student's id; the JSON files behind them
 * stay named by student code.
 */
class StudentRoutesByIdTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
            'mock_login.student_enabled' => false,
        ]);

        Storage::fake('local');

        $this->seedMasterData();
        $this->insertDepartment(10, 1);
        $this->insertDepartment(20, 2);
        $this->insertStudent(['id' => 1, 'student_code' => '6500000001', 'system_department_id' => 10]);
        $this->insertStudent(['id' => 2, 'student_code' => '6500000002', 'system_department_id' => 20]);

        foreach (['6500000001', '6500000002'] as $code) {
            $this->storeJson("data/enrollments/{$code}.json", [['course_code' => "C-{$code}"]]);
            $this->storeJson("data/enrollments_pass/{$code}.json", [['course_code' => "P-{$code}"]]);
            $this->storeJson("data/graph/by_semester/{$code}.json", [['semester' => 1, 'gpa' => 3.5]]);
            $this->storeJson("data/graph/by_group/{$code}_1.json", ['group' => 1]);
            $this->storeJson("data/grade_attempts/{$code}.json", [
                'source_import_id' => null,
                'grade_attempts' => [['course_code' => "C-{$code}"], ['course_code' => "D-{$code}"]],
            ]);
        }
    }

    public function test_admin_reads_each_data_route_by_id(): void
    {
        $token = $this->token(['role' => ['admin'], 'nontri_id' => 'admin']);

        $this->withToken($token)->getJson('/api/students/2/enrollments')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000002')
            ->assertJsonPath('data.enrollment.0.course_code', 'C-6500000002');

        $this->withToken($token)->getJson('/api/students/2/enrollment-statuses')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000002');

        $this->withToken($token)->getJson('/api/students/2/performance-summary')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000002');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function idRoutes(): array
    {
        return [
            'academic-overview' => ['GET', 'academic-overview'],
            'unattempted-courses' => ['GET', 'unattempted-courses'],
            'enrollments' => ['GET', 'enrollments'],
            'enrollment-statuses' => ['GET', 'enrollment-statuses'],
            'performance-summary' => ['GET', 'performance-summary'],
            'grades reset' => ['DELETE', 'grades'],
        ];
    }

    #[DataProvider('idRoutes')]
    public function test_unknown_id_is_not_found(string $method, string $path): void
    {
        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->json($method, "/api/students/999/{$path}", ['scope' => 'all'])
            ->assertNotFound();
    }

    public function test_student_code_in_the_url_no_longer_finds_the_student(): void
    {
        // Before the change this URL read 6500000001's files.
        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->getJson('/api/students/6500000001/enrollments')
            ->assertNotFound();
    }

    public function test_teacher_reads_a_student_of_their_faculty_by_id(): void
    {
        $token = $this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]);

        $this->withToken($token)->getJson('/api/students/1/enrollments')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000001');
        $this->withToken($token)->getJson('/api/students/2/enrollments')->assertForbidden();
    }

    public function test_student_token_without_student_id_still_reads_own_data(): void
    {
        // Tokens issued before the student_id claim: access is by nontri_id.
        $token = $this->token(['role' => ['student'], 'nontri_id' => '6500000001']);

        $this->withToken($token)->getJson('/api/students/1/performance-summary')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000001');
        $this->withToken($token)->getJson('/api/students/2/performance-summary')->assertForbidden();
    }

    public function test_admin_resets_grades_by_id_and_only_that_students_files_go(): void
    {
        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->deleteJson('/api/students/1/grades', ['scope' => 'all'])
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000001')
            ->assertJsonPath('data.reset_count', 2);

        $disk = Storage::disk('local');
        $disk->assertMissing('data/enrollments/6500000001.json');
        $disk->assertMissing('data/grade_attempts/6500000001.json');
        $disk->assertMissing('data/graph/by_group/6500000001_1.json');
        $disk->assertExists('data/enrollments/6500000002.json');
        $disk->assertExists('data/grade_attempts/6500000002.json');
    }

    public function test_student_cannot_reset_their_own_grades(): void
    {
        $this->withToken($this->token(['role' => ['student'], 'nontri_id' => '6500000001', 'student_id' => 1]))
            ->deleteJson('/api/students/1/grades', ['scope' => 'all'])
            ->assertForbidden();

        Storage::disk('local')->assertExists('data/grade_attempts/6500000001.json');
    }

    public function test_me_has_no_student_id_for_staff(): void
    {
        $this->withToken($this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.student_id', null);
    }

    private function storeJson(string $path, array $data): void
    {
        Storage::disk('local')->put($path, json_encode($data));
    }

    private function token(array $claims): string
    {
        return app(JwtIssuer::class)->issue($claims + [
            'current_role' => $claims['role'][0],
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
