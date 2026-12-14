<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use App\Services\Grades\Generation\EnrollmentRecordBuilder;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * What the grade calculator starts from: the term to plan, its courses,
 * pending courses and the GPAX baseline.
 */
class StudentAcademicOverviewTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);
        $this->seedMasterData();
        $this->studentId = $this->insertStudent([
            'student_code' => '6600000001',
            'entry_year' => 2025,
            'study_year' => 2,
            'study_semester' => 1,
            'study_period' => 'ปีที่ 2 ภาคต้น',
        ]);

        $this->storeJson('data/study_plans/3/courses.json', [[
            'curriculum_plan_id' => 3,
            'data' => [
                $this->planRow('AAA201', 3),
                $this->planRow('BBB202', 3),
            ],
        ]]);
        // AAA201 was taken a year early. GPAX: (12 + 4.5 + 3.5 + 9) / 10.
        $this->storeJson(StudentDataPaths::gradeAttempts($this->studentId), [
            'source_import_id' => 1,
            'grade_attempts' => [
                $this->attempt('X101', 'A', 4, 3),
                $this->attempt('Y102', 'D+', 1.5, 3),
                $this->attempt('Z103', 'B+', 3.5, 1),
                $this->attempt('AAA201', 'B', 3, 3),
                $this->attempt('W104', 'W', null, 3),
            ],
        ]);
        $this->storeJson(StudentDataPaths::graphBySemester($this->studentId), [[
            'study_year' => 1, 'semester' => 'ภาคปลาย', 'semester_year' => 2025, 'semester_year_be' => 2568,
            'credits' => 10, 'gpa_credits' => 10, 'gpa' => 2.9, 'gpax' => 2.9,
        ]]);
        $this->storeJson(StudentDataPaths::enrollmentsNotPass($this->studentId), [
            $this->pending('-', null, EnrollmentRecordBuilder::REQUIREMENT_ELECTIVE),
            $this->pending('01355101', 'F', EnrollmentRecordBuilder::REQUIREMENT_ELECTIVE),
            $this->pending('C301', null, EnrollmentRecordBuilder::REQUIREMENT_FIXED),
        ]);
    }

    public function test_a_course_taken_early_is_not_offered_again_next_term(): void
    {
        $this->overview()
            ->assertOk()
            ->assertJsonPath('data.next_term.year', 2)
            ->assertJsonPath('data.next_term.semester_order', 1)
            ->assertJsonPath('data.next_term.courses.*.course_code', ['BBB202']);
    }

    public function test_the_gpax_baseline_is_not_rounded(): void
    {
        $data = $this->overview()->assertOk()->json('data');

        $this->assertEqualsWithDelta(29 / 10, $data['gpax'], 1e-9);
        $this->assertSame(10, $data['cumulative_credits']);

        Storage::disk('local')->put(StudentDataPaths::gradeAttempts($this->studentId), json_encode([
            'grade_attempts' => [$this->attempt('X101', 'A', 4, 3), $this->attempt('Y102', 'C+', 2.5, 3), $this->attempt('Z103', 'D', 1, 1)],
        ]));

        // 20.5 / 7 = 2.928571..., stored rounded as 2.93.
        $this->assertEqualsWithDelta(20.5 / 7, $this->overview()->json('data.gpax'), 1e-9);
    }

    public function test_only_open_elective_credits_are_marked_as_slots(): void
    {
        $this->overview()
            ->assertOk()
            ->assertJsonPath('data.pending_courses.*.is_elective_slot', [true, false, false]);
    }

    private function overview(): TestResponse
    {
        $token = app(JwtIssuer::class)->issue([
            'role' => ['admin'], 'current_role' => 'admin', 'nontri_id' => 'admin',
            'iat' => time(), 'exp' => time() + 3600,
        ]);

        return $this->withToken($token)->getJson("/api/students/{$this->studentId}/academic-overview");
    }

    private function storeJson(string $path, array $payload): void
    {
        Storage::disk('local')->put($path, json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    private function planRow(string $code, int $credit): array
    {
        return [
            'subject_id' => crc32($code), 'plan_study_year' => 2, 'plan_semester_order' => 1,
            'course_code' => $code, 'course_name' => $code, 'credit' => $credit,
            'course_category' => 'หมวดวิชาเฉพาะ', 'courses' => null,
        ];
    }

    private function attempt(string $code, string $letter, int|float|null $point, int $credit): array
    {
        return [
            'course_code' => $code, 'enrollment_type' => 'credit', 'grade_letter' => $letter,
            'grade_point' => $point, 'credit' => $credit, 'academic_year' => 2025,
            'semester_order' => 2, 'semester' => 'ภาคปลาย', 'study_year' => 1,
        ];
    }

    private function pending(string $code, ?string $letter, string $requirement): array
    {
        return [
            'course_code' => $code, 'course_name' => $code, 'credit' => 3, 'grade_letter' => $letter,
            'course_requirement' => $requirement, 'course_category' => 'หมวดวิชาศึกษาทั่วไป',
            'enrollment_type' => 'credit', 'credit_unit' => 'credits',
        ];
    }
}
