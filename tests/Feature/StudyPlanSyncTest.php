<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Models\Sync;
use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * Syncing a study plan refreshes its stored courses and structure from CMIS
 * and regenerates the JSON of the plan's students only when the courses
 * changed.
 */
class StudyPlanSyncTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const URL = '/api/study-plans/sync';

    private const CURRICULUM_ID = 3;

    private const PLAN_ID = 42;

    private int $firstStudentId;

    private int $secondStudentId;

    private int $otherPlanStudentId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
        ]);

        $this->seedMasterData();
        DB::table('sync_types')->insert(['id' => Sync::TYPE_STUDY_PLAN, 'sync_type' => 'แผนการเรียน']);

        $this->firstStudentId = $this->insertStudent(['student_code' => '6500000001', 'study_plan_id' => self::PLAN_ID]);
        $this->secondStudentId = $this->insertStudent(['student_code' => '6500000002', 'study_plan_id' => self::PLAN_ID]);
        $this->otherPlanStudentId = $this->insertStudent(['student_code' => '6500000003', 'study_plan_id' => 99]);
    }

    public function test_a_changed_plan_is_stored_and_its_students_are_regenerated(): void
    {
        $this->fakeCmis([$this->courses('Programming')]);

        $this->sync()
            ->assertOk()
            ->assertJsonPath('data.sync_type', Sync::TYPE_STUDY_PLAN)
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.updated_count', 2)
            ->assertJsonPath('data.skipped_count', 0);

        $disk = Storage::disk('local');
        $this->assertTrue($disk->exists('data/study_plans/42/courses.json'));
        $this->assertTrue($disk->exists('data/study_plans/42/categories.json'));
        $this->assertTrue($disk->exists("data/enrollments/{$this->firstStudentId}.json"));
        $this->assertTrue($disk->exists("data/enrollments/{$this->secondStudentId}.json"));
        $this->assertFalse($disk->exists("data/enrollments/{$this->otherPlanStudentId}.json"));
        $this->assertSame(
            'Programming',
            json_decode($disk->get("data/enrollments/{$this->firstStudentId}.json"), true)[0]['course_name'],
        );
    }

    public function test_an_unchanged_plan_leaves_the_students_alone(): void
    {
        $this->fakeCmis([$this->courses('Programming')]);
        $this->sync()->assertOk();
        $disk = Storage::disk('local');
        $disk->delete("data/enrollments/{$this->firstStudentId}.json");

        $this->sync()
            ->assertOk()
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.updated_count', 0);

        $this->assertFalse($disk->exists("data/enrollments/{$this->firstStudentId}.json"));
        $this->assertStringContainsString('ไม่ต้องอัปเดตข้อมูลนิสิต', Sync::query()->latest('id')->value('error_message'));
    }

    public function test_a_course_change_on_the_next_sync_rewrites_the_students(): void
    {
        $this->fakeCmis([$this->courses('Programming'), $this->courses('Computer Programming')]);
        $this->sync()->assertOk();

        $this->sync()
            ->assertOk()
            ->assertJsonPath('data.updated_count', 2);

        $this->assertSame(
            'Computer Programming',
            json_decode(Storage::disk('local')->get("data/enrollments/{$this->secondStudentId}.json"), true)[0]['course_name'],
        );
    }

    public function test_a_category_change_alone_rewrites_the_students(): void
    {
        // The course row belongs to node 1, which starts counting hours.
        $courses = $this->courses('Training');
        $courses[0]['data'][0]['curriculum_structure_node_id'] = 1;
        $this->fakeCmis([$courses, $courses], [
            ['success' => true, 'data' => [['id' => 1, 'requirement_unit' => 'credits']], 'meta' => []],
            ['success' => true, 'data' => [['id' => 1, 'requirement_unit' => 'hours']], 'meta' => []],
        ]);
        $this->sync()->assertOk();

        $this->sync()
            ->assertOk()
            ->assertJsonPath('data.updated_count', 2);

        $this->assertSame(
            'hours',
            json_decode(Storage::disk('local')->get("data/enrollments/{$this->firstStudentId}.json"), true)[0]['credit_unit'],
        );
    }

    public function test_a_plan_outside_the_curriculum_is_refused_before_anything_is_written(): void
    {
        $this->mock(CmisApi::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getCurriculumPlans')->andReturn([['id' => 7, 'name_th' => 'แผนอื่น']]);
            $mock->shouldNotReceive('getCurriculumPlanCourses');
        });

        $this->sync()->assertStatus(409);

        $this->assertFalse(Storage::disk('local')->exists('data/study_plans/42/courses.json'));
        $this->assertSame(0, Sync::query()->where('sync_type', Sync::TYPE_STUDY_PLAN)->count());
    }

    public function test_both_ids_are_required(): void
    {
        $this->withToken($this->adminToken())
            ->postJson(self::URL, [])
            ->assertStatus(422);
    }

    private function sync(): TestResponse
    {
        return $this->withToken($this->adminToken())->postJson(self::URL, [
            'curriculum_id' => self::CURRICULUM_ID,
            'study_plan_id' => self::PLAN_ID,
        ]);
    }

    /**
     * @param  list<array>  $coursePayloads  what CMIS returns on each sync in turn
     * @param  list<array>|null  $categoryPayloads  likewise for the categories
     */
    private function fakeCmis(array $coursePayloads, ?array $categoryPayloads = null): void
    {
        $categoryPayloads ??= [['success' => true, 'data' => [['id' => 1, 'code' => 'GE']], 'meta' => []]];

        $this->mock(CmisApi::class, function (MockInterface $mock) use ($coursePayloads, $categoryPayloads): void {
            $mock->shouldReceive('getCurriculumPlans')
                ->with(self::CURRICULUM_ID)
                ->andReturn([['id' => self::PLAN_ID, 'name_th' => 'แผนสหกิจศึกษา']]);
            $mock->shouldReceive('getCurriculumPlanCourses')
                ->with(self::PLAN_ID)
                ->andReturn(...$coursePayloads);
            $mock->shouldReceive('getCurriculumCategories')
                ->with(self::PLAN_ID)
                ->andReturn(...$categoryPayloads);
        });
    }

    private function courses(string $courseName): array
    {
        return [[
            'curriculum_id' => self::CURRICULUM_ID,
            'curriculum_plan_id' => self::PLAN_ID,
            // A float, as CMIS sends it: stored as 140, it must still count as unchanged.
            'total_credits_min' => 140.0,
            'data' => [[
                'course_code' => '01204111',
                'course_name' => $courseName,
                'credit' => 3,
                'plan_study_year' => 1,
                'plan_semester_order' => 1,
                'course_category' => 'Core',
            ]],
        ]];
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
