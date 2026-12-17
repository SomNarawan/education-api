<?php

namespace Tests\Feature;

use App\Models\Student;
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

    public function test_a_course_failed_early_stays_in_the_next_term(): void
    {
        // BBB202 belongs to year 2, so it is not pending yet: only the
        // next term can offer it again.
        $this->storeJson(StudentDataPaths::gradeAttempts($this->studentId), [
            'grade_attempts' => [
                $this->attempt('AAA201', 'B', 3, 3),
                $this->attempt('BBB202', 'F', 0, 3),
            ],
        ]);

        $this->overview()
            ->assertOk()
            ->assertJsonPath('data.next_term.courses.*.course_code', ['BBB202']);
    }

    public function test_without_stored_attempts_the_baseline_comes_from_the_grade_graph(): void
    {
        Storage::disk('local')->delete(StudentDataPaths::gradeAttempts($this->studentId));

        $this->overview()
            ->assertOk()
            ->assertJsonPath('data.gpax', 2.9)
            ->assertJsonPath('data.cumulative_credits', 10);
    }

    public function test_a_saved_prediction_starts_from_the_unrounded_gpax(): void
    {
        $this->storeJson(StudentDataPaths::gradeAttempts($this->studentId), [
            'grade_attempts' => [$this->attempt('X101', 'A', 4, 3), $this->attempt('Y102', 'C+', 2.5, 3), $this->attempt('Z103', 'D', 1, 1)],
        ]);
        $token = app(JwtIssuer::class)->issue([
            'role' => ['student'], 'current_role' => 'student', 'nontri_id' => '6600000001',
            'iat' => time(), 'exp' => time() + 3600,
        ]);

        // (20.5 + 12) / 10. The rounded GPAX would give (2.93 * 7 + 12) / 10 = 3.251.
        $this->withToken($token)->postJson('/api/grade-calculations', [
            'study_year' => 2,
            'semester' => 'ภาคต้น',
            'semester_order' => 1,
            'courses' => [['code' => 'BBB202', 'name' => 'BBB202', 'credits' => 3, 'source' => 'next-semester', 'grade' => 'A']],
        ])
            ->assertCreated()
            ->assertJsonPath('data.current_gpax', 2.9286)
            ->assertJsonPath('data.current_credits', 7)
            ->assertJsonPath('data.cumulative_gpa', 3.25)
            ->assertJsonPath('data.cumulative_credits', 10);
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

    public function test_ungraded_terms_before_the_next_term_are_pending(): void
    {
        // Grades stop at year 1, the student is in year 3 by now.
        Student::query()->whereKey($this->studentId)->update(['study_year' => 3]);
        $this->storeJson('data/study_plans/3/courses.json', [[
            'curriculum_plan_id' => 3,
            'data' => [
                [...$this->planRow('01000001', 3), 'plan_study_year' => 1],
                $this->planRow('01000002', 3),
                $this->planRow('01000003', 3),
                [...$this->planRow('GE-ART', 3), 'subject_id' => null, 'courses' => [['subject_id' => 9, 'course_code' => '01000009', 'credit' => 3]]],
                [...$this->planRow('TRAIN', 240), 'subject_id' => null, 'curriculum_structure_node_id' => 77],
                [...$this->planRow('01000004', 3), 'plan_study_year' => 3],
                [...$this->planRow('GE-FREE', 6), 'plan_study_year' => 3, 'subject_id' => null, 'courses' => [['subject_id' => 8, 'course_code' => '01000008', 'credit' => 3]]],
                [...$this->planRow('01000005', 3), 'plan_study_year' => 4],
            ],
        ]]);
        $this->storeJson('data/study_plans/3/categories.json', ['data' => [['id' => 77, 'requirement_unit' => 'hours']]]);
        // 01000002 was passed early, 01000003 failed early, and half of GE-FREE is done.
        $this->storeJson(StudentDataPaths::gradeAttempts($this->studentId), [
            'source_import_id' => 1,
            'grade_attempts' => [
                $this->attempt('01000002', 'A', 4, 3),
                $this->attempt('01000003', 'F', 0, 3),
                $this->attempt('01000008', 'A', 4, 3),
            ],
        ]);
        $this->storeJson(StudentDataPaths::enrollmentsNotPass($this->studentId), [
            $this->pending('01000001', null, EnrollmentRecordBuilder::REQUIREMENT_FIXED),
        ]);

        $data = $this->overview()->assertOk()->json('data');

        $this->assertSame([
            ['01000001', null, false, null],
            ['01000003', 'F', false, null],
            ['-', null, true, 'ปีที่ 2 ภาคต้น'],
        ], array_map(fn (array $course): array => [
            $course['course_code'], $course['previous_grade'], $course['is_elective_slot'], $course['ungraded_study_period'],
        ], $data['pending_courses']));
        $this->assertSame([
            ['01000004', 3, false],
            ['-', 3, true],
        ], array_map(fn (array $course): array => [
            $course['course_code'], $course['credit'], $course['is_elective_slot'],
        ], $data['next_term']['courses']));
    }

    public function test_a_student_without_grades_sees_the_courses_of_earlier_terms(): void
    {
        Student::query()->whereKey($this->studentId)->update(['study_year' => 3]);
        Storage::disk('local')->delete([
            StudentDataPaths::gradeAttempts($this->studentId),
            StudentDataPaths::graphBySemester($this->studentId),
            StudentDataPaths::enrollmentsNotPass($this->studentId),
        ]);

        $this->overview()
            ->assertOk()
            ->assertJsonPath('data.pending_courses.*.course_name_th', ['AAA201', 'BBB202'])
            ->assertJsonPath('data.pending_courses.*.ungraded_study_period', ['ปีที่ 2 ภาคต้น', 'ปีที่ 2 ภาคต้น']);
    }

    public function test_courses_come_with_what_must_be_taken_before(): void
    {
        $condition = fn (string $code, bool $concurrent = false): array => [
            'subject_id' => 1, 'course_code' => $code, 'course_name' => "ชื่อ {$code}", 'concurrent_allowed' => $concurrent, 'note' => 'ภายใน',
        ];
        $this->storeJson('data/study_plans/3/courses.json', [[
            'curriculum_plan_id' => 3,
            'data' => [
                [...$this->planRow('BBB202', 3), 'prerequisites' => [
                    ['group_no' => 1, 'conditions' => [$condition('AAA201'), $condition('C301', true)]],
                    ['group_no' => 2, 'conditions' => [$condition('D401')]],
                ]],
                [...$this->planRow('C301', 3), 'plan_study_year' => 1, 'prerequisites' => [
                    ['group_no' => 1, 'conditions' => [$condition('X101')]],
                ]],
                [...$this->planRow('E501', 3), 'prerequisites' => null],
            ],
        ]]);

        $data = $this->overview()->assertOk()->json('data');
        $expected = fn (string $code, bool $concurrent = false): array => [
            'course_code' => $code, 'course_name_th' => "ชื่อ {$code}", 'concurrent_allowed' => $concurrent,
        ];

        $this->assertSame([
            'BBB202' => [[$expected('AAA201'), $expected('C301', true)], [$expected('D401')]],
            'E501' => [],
        ], array_column($data['next_term']['courses'], 'prerequisites', 'course_code'));
        $this->assertSame([
            '-' => [], '01355101' => [], 'C301' => [[$expected('X101')]],
        ], array_column($data['pending_courses'], 'prerequisites', 'course_code'));
    }

    public function test_a_saved_prediction_keeps_the_prerequisites(): void
    {
        $token = app(JwtIssuer::class)->issue([
            'role' => ['student'], 'current_role' => 'student', 'nontri_id' => '6600000001',
            'iat' => time(), 'exp' => time() + 3600,
        ]);
        $prerequisites = [[['course_code' => 'AAA201', 'course_name_th' => 'วิชา ก', 'concurrent_allowed' => false]]];
        $course = ['name' => 'วิชา', 'credits' => 3, 'source' => 'next-semester', 'grade' => 'A'];
        $body = fn (mixed $first): array => ['study_year' => 2, 'semester' => 'ภาคต้น', 'semester_order' => 1, 'courses' => [
            [...$course, 'code' => 'BBB202', 'prerequisites' => $first],
            [...$course, 'code' => 'E501', 'prerequisites' => []],
            [...$course, 'code' => 'F601'],
        ]];

        $this->withToken($token)->postJson('/api/grade-calculations', $body($prerequisites))->assertCreated();
        $this->withToken($token)->getJson('/api/grade-calculations/latest')
            ->assertOk()
            ->assertJsonPath('data.courses.*.prerequisites', [$prerequisites, [], []]);

        $this->withToken($token)->postJson('/api/grade-calculations', $body([[['course_name_th' => 'ไม่มีรหัส']]]))
            ->assertUnprocessable();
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
