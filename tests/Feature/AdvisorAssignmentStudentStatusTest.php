<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * The advisor assignment lists and the advisor's own student list show the
 * students of the chosen status, not only studying ones.
 */
class AdvisorAssignmentStudentStatusTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const STUDYING = 1;

    private const GRADUATED = 2;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
        ]);

        // ValidStudyPlan asks CMIS whether the study plan exists.
        $this->mock(CmisApi::class)
            ->shouldReceive('getCurriculumCategories')
            ->andReturn(['meta' => ['study_plan' => ['curriculum_id' => 4]]]);

        $this->seedMasterData();
        $this->insertStudent(['id' => 1, 'student_code' => '6500000001', 'student_status_id' => self::STUDYING, 'teacher_id' => null]);
        $this->insertStudent(['id' => 2, 'student_code' => '6500000002', 'student_status_id' => self::GRADUATED, 'teacher_id' => null]);
        $this->insertStudent(['id' => 3, 'student_code' => '6500000003', 'student_status_id' => self::STUDYING, 'teacher_id' => 'advisor']);
        $this->insertStudent(['id' => 4, 'student_code' => '6500000004', 'student_status_id' => self::GRADUATED, 'teacher_id' => 'advisor']);
        // Another study plan: never listed.
        $this->insertStudent(['id' => 5, 'student_code' => '6500000005', 'student_status_id' => self::GRADUATED, 'teacher_id' => null, 'study_plan_id' => 9]);
    }

    public function test_students_without_advisor_are_filtered_by_the_chosen_status(): void
    {
        $this->assertSame([1], $this->ids('/api/students/without-advisor', self::STUDYING));
        $this->assertSame([2], $this->ids('/api/students/without-advisor', self::GRADUATED));
    }

    public function test_advisor_students_are_filtered_by_the_chosen_status(): void
    {
        $this->assertSame([3], $this->ids('/api/students/by-advisor', self::STUDYING, ['teacher_id' => 'advisor']));
        $this->assertSame([4], $this->ids('/api/students/by-advisor', self::GRADUATED, ['teacher_id' => 'advisor']));
    }

    public function test_the_student_list_of_an_advisor_follows_the_chosen_status(): void
    {
        $this->assertSame([3], $this->ids('/api/students', self::STUDYING, ['teacher_id' => 'advisor']));
        $this->assertSame([4], $this->ids('/api/students', self::GRADUATED, ['teacher_id' => 'advisor']));
    }

    public function test_the_student_list_of_an_advisor_has_every_status_when_none_is_chosen(): void
    {
        $this->assertSame([3, 4], $this->ids('/api/students', null, ['teacher_id' => 'advisor']));
    }

    public function test_the_status_is_required(): void
    {
        $this->withToken($this->adminToken())
            ->getJson('/api/students/without-advisor?study_plan_id=3')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('student_status_id');

        $this->withToken($this->adminToken())
            ->getJson('/api/students/by-advisor?study_plan_id=3&teacher_id=advisor')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('student_status_id');
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $this->withToken($this->adminToken())
            ->getJson('/api/students/without-advisor?study_plan_id=3&student_status_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('student_status_id');
    }

    /**
     * @return list<int>
     */
    private function ids(string $uri, ?int $statusId, array $query = []): array
    {
        $query = http_build_query(['study_plan_id' => 3, 'student_status_id' => $statusId, ...$query]);

        return collect($this->withToken($this->adminToken())->getJson("{$uri}?{$query}")->assertOk()->json('data'))
            ->pluck('id')
            ->sort()
            ->values()
            ->all();
    }

    private function adminToken(): string
    {
        return app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
