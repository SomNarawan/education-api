<?php

namespace Tests\Feature;

use App\Constants\StudySemester;
use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use App\Services\External\CmisRequestException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * The student data routes take the student's id, and the JSON files behind
 * them are named by that id too.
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

        foreach ([1 => '6500000001', 2 => '6500000002'] as $id => $code) {
            $this->storeJson("data/enrollments/{$id}.json", [['course_code' => "C-{$code}"]]);
            $this->storeJson("data/enrollments_pass/{$id}.json", [['course_code' => "P-{$code}"]]);
            $this->storeJson("data/graph/by_semester/{$id}.json", [['semester' => 1, 'gpa' => 3.5]]);
            $this->storeJson("data/graph/by_group/{$id}_1.json", ['group' => 1]);
            $this->storeJson("data/grade_attempts/{$id}.json", [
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
            'grades' => ['GET', 'grades'],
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
        $disk->assertMissing('data/enrollments/1.json');
        $disk->assertMissing('data/grade_attempts/1.json');
        $disk->assertMissing('data/graph/by_group/1_1.json');
        $disk->assertExists('data/enrollments/2.json');
        $disk->assertExists('data/grade_attempts/2.json');
    }

    public function test_admin_lists_the_stored_grades_with_course_names(): void
    {
        $this->storeJson('data/grade_attempts/1.json', [
            'source_import_id' => null,
            'grade_attempts' => [
                $this->attempt('01417167', 2023, 1, 'A'),
                $this->attempt('01999999', 2023, 2, 'F'),
            ],
        ]);
        $this->storeJson('data/enrollments/1.json', [
            ['course_code' => '01417167', 'course_name' => 'คณิตศาสตร์วิศวกรรม 1', 'grade_letter' => 'A'],
            ['course_code' => '01999999', 'course_name' => null, 'grade_letter' => 'F'],
        ]);

        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->getJson('/api/students/1/grades')
            ->assertOk()
            ->assertJsonPath('data', [
                [
                    'course_code' => '01417167',
                    'course_name' => 'คณิตศาสตร์วิศวกรรม 1',
                    'grade_letter' => 'A',
                    'academic_year' => 2023,
                    'academic_year_be' => 2566,
                    'semester' => 1,
                    'semester_name' => 'ภาคต้น',
                ],
                [
                    'course_code' => '01999999',
                    'course_name' => null,
                    'grade_letter' => 'F',
                    'academic_year' => 2023,
                    'academic_year_be' => 2566,
                    'semester' => 2,
                    'semester_name' => 'ภาคปลาย',
                ],
            ]);
    }

    public function test_a_student_without_grades_has_an_empty_list(): void
    {
        Storage::disk('local')->delete('data/grade_attempts/1.json');

        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->getJson('/api/students/1/grades')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_course_reset_needs_the_course_and_its_term(): void
    {
        $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->deleteJson('/api/students/1/grades', ['scope' => 'course'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['course_code', 'academic_year', 'semester']);

        Storage::disk('local')->assertExists('data/grade_attempts/1.json');
    }

    public function test_admin_resets_one_course_of_one_term(): void
    {
        $this->mock(CmisApi::class)
            ->shouldReceive('getCurriculumPlanCourses')
            ->andReturn($this->planCourses());
        // The same course in two terms, and another course in the first term.
        $this->storeJson('data/grade_attempts/1.json', [
            'source_import_id' => null,
            'grade_attempts' => [
                $this->attempt('01417167', 2023, 1, 'F'),
                $this->attempt('01420111', 2023, 1, 'B'),
                $this->attempt('01417167', 2024, 1, 'A'),
            ],
        ]);
        $request = ['scope' => 'course', 'course_code' => '01417167', 'academic_year' => 2023, 'semester' => 1];
        $token = $this->token(['role' => ['admin'], 'nontri_id' => 'admin']);

        $this->withToken($token)->deleteJson('/api/students/1/grades', $request)
            ->assertOk()
            ->assertJsonPath('data.scope', 'course')
            ->assertJsonPath('data.course_code', '01417167')
            ->assertJsonPath('data.reset_count', 1);

        $stored = json_decode(Storage::disk('local')->get('data/grade_attempts/1.json'), true)['grade_attempts'];
        $this->assertSame(
            [['01420111', 2023], ['01417167', 2024]],
            array_map(fn (array $attempt): array => [$attempt['course_code'], $attempt['academic_year']], $stored),
        );
        $terms = json_decode(Storage::disk('local')->get('data/graph/by_semester/1.json'), true);
        $this->assertSame(['B'], array_column($terms[0]['enrollments'], 'grade_letter'));
        $this->assertEquals(3, $terms[0]['gpa']);

        $this->withToken($token)->deleteJson('/api/students/1/grades', $request)
            ->assertOk()
            ->assertJsonPath('data.reset_count', 0)
            ->assertJsonPath('message', 'ไม่พบเกรดของรายวิชาที่เลือก');
    }

    /**
     * @return array<string, array{array<string, int|string>}>
     */
    public static function planScopes(): array
    {
        return [
            'course' => [['scope' => 'course', 'course_code' => '01417167', 'academic_year' => 2022, 'semester' => 1]],
            'semester' => [['scope' => 'semester', 'study_year' => 1, 'semester' => 1]],
        ];
    }

    #[DataProvider('planScopes')]
    public function test_reset_uses_the_stored_plan_while_cmis_is_down(array $request): void
    {
        $this->cmisIsDown();
        $this->storeJson('data/study_plans/3/courses.json', $this->planCourses());
        $this->storeGradeOfFirstTerm();

        $this->resetAsAdmin($request)
            ->assertOk()
            ->assertJsonPath('data.reset_count', 1);
    }

    public function test_an_empty_plan_from_cmis_does_not_replace_the_stored_one(): void
    {
        $this->mock(CmisApi::class)
            ->shouldReceive('getCurriculumPlanCourses')
            ->andReturn([['curriculum_plan_id' => 3, 'data' => []]]);
        $this->storeJson('data/study_plans/3/courses.json', $this->planCourses());
        $this->storeGradeOfFirstTerm();

        $this->resetAsAdmin(self::planScopes()['course'][0])->assertOk();

        $this->assertEquals(
            $this->planCourses(),
            json_decode(Storage::disk('local')->get('data/study_plans/3/courses.json'), true),
        );
    }

    #[DataProvider('planScopes')]
    public function test_reset_without_any_plan_says_why_and_removes_nothing(array $request): void
    {
        $this->cmisIsDown();
        $this->storeGradeOfFirstTerm();
        $before = Storage::disk('local')->get('data/grade_attempts/1.json');

        $this->resetAsAdmin($request)
            ->assertConflict()
            ->assertJsonPath('message', __('errors.student.study_plan_unavailable'));

        $this->assertSame($before, Storage::disk('local')->get('data/grade_attempts/1.json'));
    }

    public function test_reset_for_a_student_without_a_study_plan_says_so(): void
    {
        DB::table('students')->where('id', 1)->update(['study_plan_id' => 0]);

        $this->resetAsAdmin(self::planScopes()['course'][0])
            ->assertConflict()
            ->assertJsonPath('message', __('errors.student.study_plan_missing'));
    }

    public function test_student_cannot_reset_their_own_grades(): void
    {
        $this->withToken($this->token(['role' => ['student'], 'nontri_id' => '6500000001', 'student_id' => 1]))
            ->deleteJson('/api/students/1/grades', ['scope' => 'all'])
            ->assertForbidden();

        Storage::disk('local')->assertExists('data/grade_attempts/1.json');
    }

    public function test_me_has_no_student_id_for_staff(): void
    {
        $this->withToken($this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.student_id', null);
    }

    private function resetAsAdmin(array $request): TestResponse
    {
        return $this->withToken($this->token(['role' => ['admin'], 'nontri_id' => 'admin']))
            ->deleteJson('/api/students/1/grades', $request);
    }

    private function cmisIsDown(): void
    {
        $this->mock(CmisApi::class)
            ->shouldReceive('getCurriculumPlanCourses')
            ->andThrow(new CmisRequestException('Unable to connect to the CMIS service.'));
    }

    /** One grade of the entry year, with the student now in a later year. */
    private function storeGradeOfFirstTerm(): void
    {
        DB::table('students')->where('id', 1)->update(['study_year' => 2, 'study_semester' => 1]);
        $this->storeJson('data/grade_attempts/1.json', [
            'source_import_id' => null,
            'grade_attempts' => [$this->attempt('01417167', 2022, 1, 'A')],
        ]);
    }

    private function planCourses(): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/grade_generator/study_plan_3_courses.json')),
            true,
        );
    }

    private function attempt(string $courseCode, int $year, int $semester, string $grade): array
    {
        return [
            'course_code' => $courseCode,
            'enrollment_type' => 'credit',
            'grade_letter' => $grade,
            'grade_point' => ['A' => 4, 'B' => 3, 'F' => 0][$grade],
            'academic_year' => $year,
            'semester_order' => $semester,
            'semester' => StudySemester::nameTh($semester),
        ];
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
