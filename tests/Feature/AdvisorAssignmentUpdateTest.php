<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use App\Services\External\CmisNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * PATCH /api/students/advisor: what is saved, and what a screen loaded
 * before another admin's change is told.
 */
class AdvisorAssignmentUpdateTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);

        $cmis = $this->mock(CmisApi::class);
        $cmis->shouldReceive('getCurriculumCategories')
            ->andReturnUsing(function (int $studyPlanId): array {
                if ($studyPlanId !== 3) {
                    throw new CmisNotFoundException('CMIS service request failed with status 404');
                }

                return ['meta' => ['study_plan' => ['curriculum_id' => 4]]];
            });
        $cmis->shouldReceive('getCurriculumPersonnel')->with(4)->andReturn([
            ['external_id' => 'advisor', 'full_name' => 'อ.ที่ปรึกษา หนึ่ง', 'roles' => ['curriculum_instructor']],
            ['external_id' => 'other', 'full_name' => 'อ.อีก คน', 'roles' => ['curriculum_instructor']],
            ['external_id' => 'staff', 'full_name' => 'เจ้าหน้าที่', 'roles' => ['staff']],
        ]);

        $this->seedMasterData();
        $this->insertStudent(['id' => 1, 'student_code' => '6500000001', 'teacher_id' => null]);
        $this->insertStudent(['id' => 2, 'student_code' => '6500000002', 'teacher_id' => 'advisor', 'teacher_full_name' => 'อ.ที่ปรึกษา หนึ่ง']);
        $this->insertStudent(['id' => 3, 'student_code' => '6500000003', 'teacher_id' => 'other', 'teacher_full_name' => 'อ.อีก คน']);
        $this->insertStudent(['id' => 4, 'student_code' => '6500000004', 'teacher_id' => null, 'study_plan_id' => 9]);
    }

    public function test_it_assigns_and_removes_in_one_save(): void
    {
        $this->save([1], [2])
            ->assertOk()
            ->assertJsonPath('data.assigned_count', 1)
            ->assertJsonPath('data.removed_count', 1);

        $this->assertSame('advisor', $this->advisorOf(1));
        $this->assertSame('อ.ที่ปรึกษา หนึ่ง', DB::table('students')->where('id', 1)->value('teacher_full_name'));
        $this->assertNull($this->advisorOf(2));
    }

    public function test_a_student_another_admin_assigned_is_named_by_code_and_advisor(): void
    {
        $this->save([1, 3], [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.assign_student_ids.0', 'นิสิตมีอาจารย์ที่ปรึกษาคนอื่นอยู่แล้ว: 6500000003 (อ.อีก คน)');

        $this->assertNull($this->advisorOf(1));
    }

    public function test_removing_a_student_another_admin_moved_is_refused(): void
    {
        $this->save([], [3])
            ->assertUnprocessable()
            ->assertJsonPath('errors.remove_student_ids.0', 'นิสิตไม่ได้อยู่ในที่ปรึกษาของอาจารย์ท่านนี้แล้ว: 6500000003 (อ.อีก คน)');

        $this->assertSame('other', $this->advisorOf(3));
    }

    public function test_removing_a_student_already_without_advisor_changes_nothing(): void
    {
        $this->save([], [1])->assertOk()->assertJsonPath('data.removed_count', 0);
    }

    public function test_a_student_of_another_study_plan_is_named_by_code(): void
    {
        $this->save([4], [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.student_ids.0', 'นิสิตไม่ได้อยู่ในแผนการเรียนที่เลือก: 6500000004');
    }

    public function test_an_unknown_study_plan_is_a_validation_error(): void
    {
        $this->save([1], [], studyPlanId: 999)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('study_plan_id');
    }

    public function test_the_advisor_must_teach_in_the_curriculum(): void
    {
        foreach (['nobody', 'staff'] as $teacherId) {
            $this->save([1], [], $teacherId)
                ->assertUnprocessable()
                ->assertJsonPath('errors.teacher_id.0', 'อาจารย์ที่ปรึกษาไม่อยู่ในรายชื่ออาจารย์ของหลักสูตรนี้');
        }

        $this->assertNull($this->advisorOf(1));
    }

    public function test_students_of_an_advisor_who_left_the_curriculum_can_be_removed(): void
    {
        DB::table('students')->where('id', 1)->update(['teacher_id' => 'retired']);

        $this->save([], [1], 'retired')->assertOk()->assertJsonPath('data.removed_count', 1);
        $this->assertNull($this->advisorOf(1));
    }

    private function save(array $assign, array $remove, string $teacherId = 'advisor', int $studyPlanId = 3): TestResponse
    {
        $token = app(JwtIssuer::class)->issue([
            'role' => ['admin'], 'current_role' => 'admin', 'nontri_id' => 'admin',
            'iat' => time(), 'exp' => time() + 3600,
        ]);

        return $this->withToken($token)->patchJson('/api/students/advisor', [
            'study_plan_id' => $studyPlanId,
            'teacher_id' => $teacherId,
            'teacher_full_name' => 'อ.ที่ปรึกษา หนึ่ง',
            'assign_student_ids' => $assign,
            'remove_student_ids' => $remove,
        ]);
    }

    private function advisorOf(int $studentId): ?string
    {
        return DB::table('students')->where('id', $studentId)->value('teacher_id');
    }
}
