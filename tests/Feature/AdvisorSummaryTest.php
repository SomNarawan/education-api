<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use App\Services\Grades\StudentGradeJsonGenerator;
use App\Services\Students\AdvisorPlanUnits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\ReadsEducationDashboardData;
use Tests\TestCase;

class AdvisorSummaryTest extends TestCase
{
    use BuildsSchoolRecords {
        insertStudent as insertSchoolStudent;
    }
    use ReadsEducationDashboardData;
    use RefreshDatabase;

    private const URL = 'http://localhost/api/students/advisor-summary';

    private const HISTORY_URL = self::URL.'/history';

    private const DEPARTMENT_URL = 'http://localhost/api/students/department-dashboard';

    protected function setUp(): void
    {
        parent::setUp();
        $this->readDashboardsFromEducation();

        // Plan status is read from the per-student JSON files: never the real ones.
        Storage::fake('local');

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
            'mock_login.student_enabled' => true,
        ]);

        $this->seedMasterData();

        $this->insertStudent('1', 'fengone', 'อาจารย์หนึ่ง', 1, 2022, 3.25, 1);
        $this->insertStudent('2', 'fengone', 'อาจารย์หนึ่ง', 1, 2022, 3.24, 1);
        $this->insertStudent('3', 'fengone', 'อาจารย์หนึ่ง', 1, 2022, 2.00, 2);
        $this->insertStudent('4', 'fengone', 'อาจารย์หนึ่ง', 1, 2023, 1.99, 2);
        $this->insertStudent('5', 'fengone', 'อาจารย์หนึ่ง', 1, 2023, 1.75, 3);
        $this->insertStudent('6', 'fengone', 'อาจารย์หนึ่ง', 1, 2023, 1.74, 3);
        $this->insertStudent('7', 'fengone', 'อาจารย์หนึ่ง', 1, 2023, 0.00, 4);
        $this->insertStudent('8', 'fengone', 'อาจารย์หนึ่ง', 1, 2023, null, 4);
        $this->insertStudent('9', 'fengone', 'อาจารย์หนึ่ง', 2, 2019, 3.90, 4);
        $this->insertStudent('10', 'fengone', 'อาจารย์หนึ่ง', 3, 2021, 1.00);
        $this->insertStudent('11', 'fengtwo', 'อาจารย์สอง', 1, 2022, 3.50);
        $this->insertStudent('12', 'fengtwo', 'อาจารย์สอง', 2, 2020, 3.00);
        $this->insertStudent('13', null, null, 1, 2022, 3.00);
        $this->insertSchoolStudent([
            'student_code' => '14', 'teacher_id' => 'fengone', 'teacher_full_name' => 'อาจารย์หนึ่ง',
            'student_status_id' => 1, 'entry_year' => 2022, 'gpax' => 3.80, 'deleted_at' => now(),
        ]);
    }

    public function test_teacher_gets_only_own_students_split_by_status_and_gpax_range(): void
    {
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data');

        $this->assertSame('fengone', $data['teacher_id']);
        $this->assertSame('อาจารย์หนึ่ง', $data['teacher_full_name']);
        $this->assertSame(
            ['all' => 10, 'studying' => 8, 'graduated' => 1, 'retired' => 1, 'other' => 0],
            $data['totals'],
        );
        $this->assertSame(
            [
                'range_3_25_4_00' => 1,
                'range_2_00_3_24' => 2,
                'range_1_75_1_99' => 2,
                'range_0_00_1_74' => 2,
                'no_gpax' => 1,
            ],
            $data['studying_gpax'],
        );
        $this->assertArrayNotHasKey('advisors', $data);
    }

    public function test_department_dashboard_requires_the_department_head_in_teacher_mode(): void
    {
        foreach ([
            $this->headersFor(['teacher'], 'teacher', 'fengone', 1),
            $this->headersFor(['teacher', 'admin', 'department_head'], 'admin', 'fengone', 1),
            $this->headersFor(['teacher', 'department_head'], 'teacher', 'fengone'),
        ] as $headers) {
            foreach (['', '/history', '/history/2022/1', '/gpax/range_2_00_3_24'] as $path) {
                $this->getJson(self::DEPARTMENT_URL.$path, $headers)->assertForbidden();
            }
        }
    }

    public function test_department_dashboard_scopes_counts_and_student_details_to_the_heads_department_and_selected_advisor(): void
    {
        $this->insertDepartment(2);
        $this->insertSchoolStudent([
            'student_code' => '15', 'teacher_id' => 'outside-only', 'teacher_full_name' => 'Outside advisor',
            'system_department_id' => 2, 'student_status_id' => 1, 'entry_year' => 2022, 'gpax' => 3.00,
        ]);
        DB::table('students')->where('student_code', '2')->update(['system_department_id' => 2]);

        foreach (['1', '2', '11'] as $code) {
            Storage::disk('local')->put("data/grade_attempts/$code.json", json_encode(['grade_attempts' => [[
                'student_code' => $code, 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1,
                'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'A', 'grade_point' => 4,
            ]]]));
        }

        $headers = $this->headersFor(['teacher', 'department_head'], 'teacher', 'fengone', 1);
        $all = $this->getJson(self::DEPARTMENT_URL.'?department_id=2', $headers)->assertOk()
            ->assertJsonPath('data.totals.all', 12)->assertJsonPath('data.totals.studying', 9)->json('data');
        $this->assertEqualsCanonicalizing(['fengone', 'fengtwo'], array_column($all['advisors'], 'teacher_id'));
        $breakdown = collect($all['advisor_breakdown'])->keyBy('teacher_id');
        $this->assertSame(7, $breakdown['fengone']['studying']);
        $this->assertSame(1, $breakdown['fengtwo']['studying']);
        $this->assertSame(1, $breakdown['']['studying']);
        $this->assertSame($all['plan_status']['unknown'], $breakdown->sum('plan.unknown'));

        $this->getJson(self::DEPARTMENT_URL.'?teacher_id=fengone', $headers)->assertOk()
            ->assertJsonPath('data.totals.all', 9);
        $this->getJson(self::DEPARTMENT_URL.'?teacher_id=outside-only', $headers)->assertOk()
            ->assertJsonPath('data.totals.all', 0)->assertJsonPath('data.teacher_full_name', null);

        $this->getJson(self::DEPARTMENT_URL.'/history', $headers)->assertOk()
            ->assertJsonPath('data.history_coverage.with_grades', 2);
        $this->getJson(self::DEPARTMENT_URL.'/history?teacher_id=fengone', $headers)->assertOk()
            ->assertJsonPath('data.history_coverage.with_grades', 1);
        $term = $this->getJson(self::DEPARTMENT_URL.'/history/2022/1?teacher_id=fengone', $headers)->assertOk()->json('data.students');
        $this->assertSame(['1'], array_column($term, 'student_code'));
        $this->assertSame('อาจารย์หนึ่ง', $term[0]['advisor_name']);
        $gpax = $this->getJson(self::DEPARTMENT_URL.'/gpax/range_2_00_3_24?teacher_id=fengone', $headers)->assertOk()->json('data.students');
        $this->assertSame(['3'], array_column($gpax, 'student_code'));
    }

    public function test_department_advisor_trends_use_available_terms_and_department_membership(): void
    {
        $this->insertDepartment(2);
        DB::table('students')->where('student_code', '2')->update(['system_department_id' => 2]);
        DB::table('students')->where('student_code', '1')->update(['study_plan_id' => 3]);
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [[
            'course_code' => '00000001', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1,
        ]]]));

        foreach ([
            '1' => [[2022, 1, 'F'], [2023, 1, 'F'], [2024, 1, 'A']],
            '2' => [[2024, 1, 'A']],
            '3' => [[2021, 1, 'A'], [2025, 3, 'A'], [2025, 7, 'A', 'ภาคพิเศษตามข้อมูล']],
            '11' => [[2024, 1, 'A'], [2024, 2, 'A']],
            '13' => [[2024, 1, 'A']],
        ] as $code => $terms) {
            Storage::disk('local')->put("data/grade_attempts/$code.json", json_encode(['grade_attempts' => array_map(
                fn (array $term) => [
                    'student_code' => (string) $code, 'academic_year' => $term[0], 'study_year' => 1,
                    'semester_order' => $term[1], 'semester' => $term[3] ?? null, 'course_code' => '00000001', 'enrollment_type' => 'credit',
                    'credit' => 3, 'grade_letter' => $term[2], 'grade_point' => $term[2] === 'A' ? 4 : 0,
                ],
                $terms,
            )]));
        }

        $headers = $this->headersFor(['teacher', 'department_head'], 'teacher', 'fengone', 1);
        $trends = $this->getJson(self::DEPARTMENT_URL.'/history', $headers)->assertOk()->json('data.advisor_trends');
        // All terms with results are sent, including summer and a named custom term.
        $this->assertSame([2021, 2022, 2023, 2024, 2024, 2025, 2025], array_column($trends, 'academic_year'));
        $this->assertSame([1, 1, 1, 1, 2, 3, 7], array_column($trends, 'semester_order'));
        $this->assertSame('ภาคฤดูร้อน', $trends[5]['semester_name']);
        $this->assertSame('ภาคพิเศษตามข้อมูล', $trends[6]['semester_name']);
        $this->assertSame(['fengone'], array_column($trends[5]['advisors'], 'teacher_id'));
        $this->assertSame(['fengone'], array_column($trends[6]['advisors'], 'teacher_id'));
        array_shift($trends);
        $this->assertSame(1, $trends[0]['advisors'][0]['off_plan']);
        $this->assertSame(1, $trends[1]['advisors'][0]['off_plan']);
        $latestFirstTerm = collect($trends[2]['advisors'])->keyBy('teacher_id');
        $this->assertEqualsCanonicalizing(['fengone', 'fengtwo'], $latestFirstTerm->keys()->all());
        $this->assertSame(1, $latestFirstTerm['fengone']['on_plan']);
        $this->assertSame(0, $latestFirstTerm['fengone']['unknown']);
        $this->assertSame(1, $latestFirstTerm['fengtwo']['unknown']);
        $this->assertSame(['fengtwo'], array_column($trends[3]['advisors'], 'teacher_id'));
        $this->getJson(self::DEPARTMENT_URL.'/history?teacher_id=fengone', $headers)->assertOk()
            ->assertJsonMissingPath('data.advisor_trends');
        $this->assertArrayNotHasKey('advisor_trends', $this->history());
    }

    public function test_department_advisor_rosters_match_the_active_student_counts(): void
    {
        $this->insertDepartment(2);
        foreach ([
            ['15', '', 1, 1, null],
            ['16', null, 2, 1, null],
            ['17', '', 1, 2, null],
            ['18', '', 1, 1, now()],
        ] as [$code, $teacherId, $departmentId, $statusId, $deletedAt]) {
            $this->insertSchoolStudent([
                'student_code' => $code, 'teacher_id' => $teacherId, 'system_department_id' => $departmentId,
                'student_status_id' => $statusId, 'deleted_at' => $deletedAt,
            ]);
        }

        $headers = $this->headersFor(['teacher', 'department_head'], 'teacher', 'fengone', 1);
        $overview = $this->getJson(self::DEPARTMENT_URL, $headers)->assertOk()->json('data');
        $students = collect($overview['by_entry_year'])->flatMap(fn (array $year) => $year['students']);
        $rosters = $students->filter(fn (array $student) => array_key_exists('teacher_id', $student))->groupBy('teacher_id');
        foreach ($overview['advisor_breakdown'] as $advisor) {
            $this->assertSame($advisor['studying'], $rosters[$advisor['teacher_id'] ?? '']->count());
        }
        $this->assertEqualsCanonicalizing(['13', '15'], $rosters['']->pluck('student_code')->all());
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4', '5', '6', '7', '8'], $rosters['fengone']->pluck('student_code')->all());
        $this->assertSame(['11'], $rosters['fengtwo']->pluck('student_code')->all());
        $this->getJson(self::DEPARTMENT_URL.'?teacher_id=fengone', $headers)->assertOk()
            ->assertJsonMissingPath('data.by_entry_year.0.students.0.teacher_id');
    }

    public function test_annual_gpa_is_credit_weighted_includes_summer_and_later_passes_do_not_rewrite_history(): void
    {
        DB::table('students')->where('student_code', '1')->update(['study_plan_id' => 3]);
        $attempt = ['student_code' => '1', 'enrollment_type' => 'credit', '_is_in_plan' => true, 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'credit' => 3, 'course_code' => '00000001', 'grade_letter' => 'A', 'grade_point' => 4];
        $attempts = [
            $attempt,
            [...$attempt, 'course_code' => '00000002', 'credit' => 1, 'semester_order' => 2, 'semester' => 'ภาคปลาย', 'grade_letter' => 'F', 'grade_point' => 0],
            [...$attempt, 'course_code' => '00000003', 'credit' => 6, 'semester_order' => 3, 'semester' => 'ภาคฤดูร้อน'],
            [...$attempt, 'course_code' => 'TRAIN', 'credit' => 240, 'semester_order' => 3, 'semester' => 'ภาคฤดูร้อน', 'enrollment_type' => 'hour', 'grade_letter' => 'P', 'grade_point' => null],
            [...$attempt, 'course_code' => '00000002', 'credit' => 1, 'academic_year' => 2023, 'study_year' => 2],
        ];
        $row = ['course_code' => '00000001', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1, 'course_name' => 'A', 'course_category' => 'Core'];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => $attempts]));
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'total_credits_min' => 4, 'data' => [$row, [...$row, 'course_code' => '00000002', 'credit' => 1, 'plan_semester_order' => 2]]]));
        Storage::disk('local')->put('data/enrollments_not_pass/1.json', '[]');

        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data');
        $history = $this->history();
        $this->assertSame(3.6, $history['gpa_by_study_year'][0]['cohorts'][0]['students'][0]['gpa']);
        $this->assertSame(1, $history['gpa_by_study_year'][0]['cohorts'][0]['ranges']['range_3_25_4_00']);
        $terms = collect($history['academic_terms'])->keyBy('term_label');
        $this->assertArrayNotHasKey('students', $terms['2565 ภาคปลาย']);
        $this->assertSame(1, $terms['2565 ภาคต้น']['on_plan']);
        $this->assertSame(1, $terms['2565 ภาคปลาย']['off_plan']);
        $this->assertSame(1, $terms['2566 ภาคต้น']['on_plan']);
        $this->assertSame(1, $terms['2565 ภาคฤดูร้อน']['off_plan']);
        $this->assertEquals(3.6, $this->termStudents(2022, 3)[0]['gpax']);
        $pastStudent = $this->termStudents(2022, 2)[0];
        $this->assertSame(1, $pastStudent['pending_count']);
        $this->assertSame(1, $pastStudent['term_study_year']);
        $this->assertSame(['00000002'], array_column($pastStudent['pending_courses'], 'course_code'));
        // The course failed in 2565 ภาคปลาย and was passed later, which is shown without changing that term.
        $this->assertSame('F', $pastStudent['pending_courses'][0]['grade_letter']);
        $this->assertTrue($pastStudent['pending_courses'][0]['resolved']);
        $this->assertSame('2566 ภาคต้น', $pastStudent['pending_courses'][0]['resolved_term_label']);
        $this->assertSame([], $data['off_plan_students']);
        $this->assertCount(4, $history['academic_terms']);
    }

    public function test_annual_chart_reads_all_semester_codes_from_the_grade_attempts(): void
    {
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'enrollment_type' => 'credit', 'credit' => 1, 'course_code' => '00000001', 'semester_order' => 1, 'semester' => 'ภาคต้น', 'grade_point' => 0, 'grade_letter' => 'F'];
        $attempts = [$attempt,
            [...$attempt, 'course_code' => '00000002', 'semester_order' => 3, 'semester' => 'ภาคฤดูร้อน', 'grade_point' => 3, 'grade_letter' => 'B'],
            [...$attempt, 'course_code' => '00000003', 'semester_order' => 7, 'semester' => 'ภาคพิเศษตามข้อมูล', 'credit' => 2, 'grade_point' => 4, 'grade_letter' => 'A'],
            [...$attempt, 'course_code' => 'TRAIN', 'semester_order' => 3, 'credit' => 240, 'enrollment_type' => 'hour', 'grade_point' => null, 'grade_letter' => 'P']];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => $attempts]));
        $data = $this->history();
        $this->assertSame(2.75, $data['gpa_by_study_year'][0]['cohorts'][0]['students'][0]['gpa']);
        $this->assertCount(1, $data['gpa_by_study_year'][0]['cohorts'][0]['students']);
        $this->assertSame(1, $data['history_coverage']['with_grades']);
        $this->assertSame(3.25, $data['gpa_by_study_year'][0]['cohorts'][0]['students'][0]['current_gpax']);
        $this->assertSame([1, 3, 7], array_column($data['academic_terms'], 'semester_order'));
        $this->assertSame('ภาคพิเศษตามข้อมูล', $data['academic_terms'][2]['semester_name']);
        $this->assertSame('2565 ภาคพิเศษตามข้อมูล', $data['academic_terms'][2]['term_label']);
    }

    public function test_term_history_includes_summer_and_custom_terms_from_the_grade_attempts(): void
    {
        DB::table('students')->where('student_code', '1')->update(['study_plan_id' => 3]);
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'F', 'grade_point' => 0];
        $attempts = [$attempt,
            [...$attempt, 'semester_order' => 3, 'semester' => 'ภาคฤดูร้อน', 'grade_letter' => 'B', 'grade_point' => 3],
            [...$attempt, 'course_code' => '00000002', 'semester_order' => 7, 'semester' => 'ภาคพิเศษตามข้อมูล', 'credit' => 1, 'grade_letter' => 'A', 'grade_point' => 4]];
        $row = ['course_code' => '00000001', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1, 'course_name' => 'A', 'course_category' => 'Core'];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => $attempts]));
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [$row, [...$row, 'course_code' => '00000002', 'credit' => 1, 'plan_semester_order' => 7]]]));
        $terms = collect($this->history()['academic_terms'])->keyBy('semester_order');
        $this->assertSame([1, 3, 7], $terms->keys()->all());
        $this->assertSame(1, $terms[1]['off_plan']);
        $first = $this->termStudents(2022, 1)[0];
        $this->assertSame(1, $first['pending_count']);
        $this->assertSame(['00000001'], array_column($first['pending_courses'], 'course_code'));
        $this->assertSame('F', $first['pending_courses'][0]['grade_letter']);
        $this->assertSame('2565 ภาคฤดูร้อน', $first['pending_courses'][0]['resolved_term_label']);
        $this->assertSame(1, $terms[3]['on_plan']);
        $this->assertEquals(1.5, $this->termStudents(2022, 3)[0]['gpax']);
        $this->assertSame('ภาคฤดูร้อน', $terms[3]['semester_name']);
        $this->assertSame('ภาคพิเศษตามข้อมูล', $terms[7]['semester_name']);
        $this->assertEquals(1.86, $this->termStudents(2022, 7)[0]['gpax']);
        $this->assertCount(1, $this->termStudents(2022, 3));
    }

    public function test_term_status_is_unknown_when_the_student_has_no_study_plan_file(): void
    {
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'A', 'grade_point' => 4];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [$attempt]]));
        $data = $this->history();
        $this->assertSame(1, $data['academic_terms'][0]['unknown']);
        $this->assertSame(0, $data['academic_terms'][0]['on_plan'] + $data['academic_terms'][0]['off_plan']);
        $this->assertEquals(4, $this->termStudents(2022, 1)[0]['gpax']);
    }

    public function test_a_course_that_is_still_missing_has_no_grade_and_is_not_resolved(): void
    {
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'A', 'grade_point' => 4];
        $row = ['course_code' => '00000001', 'course_name' => 'A', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [$attempt, [...$attempt, 'semester_order' => 2, 'semester' => 'ภาคปลาย', 'course_code' => '00000005']]]));
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [$row, [...$row, 'course_code' => '00000002', 'course_name' => 'Never taken', 'plan_semester_order' => 2]]]));
        $course = $this->termStudents(2022, 2)[0]['pending_courses'][0];
        $this->assertSame('00000002', $course['course_code']);
        $this->assertNull($course['grade_letter']);
        $this->assertFalse($course['resolved']);
        $this->assertNull($course['resolved_term_label']);
    }

    public function test_each_missing_course_of_a_past_term_shows_whether_it_has_been_passed_since(): void
    {
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'F', 'grade_point' => 0];
        $row = ['credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [
            [...$attempt, 'course_code' => '00000001'],
            [...$attempt, 'course_code' => '00000002'],
            [...$attempt, 'course_code' => '00000001', 'academic_year' => 2023, 'study_year' => 2, 'grade_letter' => 'B', 'grade_point' => 3],
        ]]));
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [
            [...$row, 'course_code' => '00000001', 'course_name' => 'Passed later'],
            [...$row, 'course_code' => '00000002', 'course_name' => 'Still missing'],
        ]]));
        $term = $this->history()['academic_terms'][0];
        $this->assertSame(1, $term['off_plan']);
        $resolved = array_column($this->termStudents(2022, 1)[0]['pending_courses'], 'resolved', 'course_code');
        $this->assertTrue($resolved['00000001']);
        $this->assertFalse($resolved['00000002']);
    }

    public function test_a_group_slot_is_filled_by_any_course_with_the_same_code_prefix(): void
    {
        $attempt = ['student_code' => '1', 'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'course_code' => '01175123', 'enrollment_type' => 'credit', 'credit' => 3, 'grade_letter' => 'B', 'grade_point' => 3];
        $group = ['course_code' => '01175xxx', 'course_name' => 'Elective group', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1, 'courses' => []];
        $fixed = ['course_code' => '00000009', 'course_name' => 'Fixed', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 2];
        Storage::disk('local')->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [$attempt]]));
        Storage::disk('local')->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [$group, $fixed]]));
        // Only the first term has grades: the group slot is passed, the fixed course is not due yet.
        $this->assertSame(1, $this->history()['academic_terms'][0]['on_plan']);
    }

    public function test_current_off_plan_report_excludes_resolved_failures_and_contains_student_identity(): void
    {
        DB::table('students')->where('student_code', '1')->update(['title_id' => 1, 'first_name_th' => 'สมชาย', 'last_name_th' => 'ทดสอบ', 'study_plan_id' => 3]);
        $course = ['course_code' => '00000001', 'course_name' => 'วิชาที่ผ่านแล้ว', 'credit' => 3, 'course_category' => 'Core', 'plan_study_year' => 1, 'plan_semester_order' => 1];
        $plan = ['curriculum_plan_id' => 3, 'total_credits_min' => 9, 'data' => [$course,
            [...$course, 'course_code' => '00000002', 'course_name' => 'วิชาที่ยังไม่ผ่าน'],
            [...$course, 'course_code' => '00000003', 'course_name' => 'วิชาที่ยังไม่ได้เรียน', 'plan_semester_order' => 2]]];
        $attempt = ['student_code' => '1', 'course_code' => '00000001', 'academic_year' => 2022, 'semester_order' => 1, 'semester' => 'ภาคต้น', 'enrollment_type' => 'credit', 'grade_letter' => 'F', 'grade_point' => 0];
        app(StudentGradeJsonGenerator::class)->generate('1', [$attempt,
            [...$attempt, 'semester_order' => 2, 'semester' => 'ภาคปลาย', 'grade_letter' => 'B', 'grade_point' => 3],
            [...$attempt, 'course_code' => '00000002', 'semester_order' => 2, 'semester' => 'ภาคปลาย']], $plan, 3);
        // A second student who has recovered completely must not appear in this report.
        Storage::disk('local')->put('data/enrollments_not_pass/2.json', '[]');
        Storage::disk('local')->put('data/enrollments_pass/2.json', json_encode([['course_code' => '00000001', 'grade_letter' => 'F, C']]));
        Storage::disk('local')->put('data/enrollments_not_pass/11.json', json_encode([['course_code' => '00000002', 'grade_letter' => 'F', 'credit' => 3]]));
        Storage::disk('local')->put('data/enrollments_not_pass/14.json', json_encode([['course_code' => '00000002', 'grade_letter' => 'F', 'credit' => 3]]));
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data');
        $this->assertCount(1, $data['off_plan_students']);
        $student = $data['off_plan_students'][0];
        $this->assertSame('นายสมชาย ทดสอบ', $student['full_name_th']);
        $this->assertSame(1, $student['study_year']);
        $this->assertSame(2, $student['pending_count']);
        $this->assertEquals(6, $student['pending_credits']);
        $this->assertSame(['00000002', '00000003'], array_column($student['pending_courses'], 'course_code'));
        $this->assertEquals(1, $student['current_gpax']);
        $cohortStudent = collect($data['by_entry_year'])->flatMap(fn ($cohort) => $cohort['students'])->firstWhere('student_code', '1');
        $this->assertSame('นายสมชาย ทดสอบ', $cohortStudent['full_name_th']);
        $this->assertSame('นายสมชาย ทดสอบ', $this->history()['gpa_by_study_year'][0]['cohorts'][0]['students'][0]['full_name_th']);
        // The latest term with grades of each off-plan student is part of the overview.
        $this->assertSame(['academic_year' => 2022, 'semester_order' => 2, 'term_label' => '2565 ภาคปลาย'], $student['latest_grade_term']);
        $this->assertSame(1, $data['plan_status']['off_plan']);
        $this->assertArrayNotHasKey('advisor_name', $student);

        $headers = $this->headersFor(['teacher', 'department_head'], 'teacher', 'fengone', 1);
        $this->getJson(self::DEPARTMENT_URL.'?teacher_id=fengone', $headers)->assertOk()
            ->assertJsonPath('data.off_plan_students.0.advisor_name', 'อาจารย์หนึ่ง');
    }

    public function test_advisor_matches_elective_prerequisites_only_when_the_course_version_is_unambiguous(): void
    {
        DB::table('students')->where('student_code', '1')->update(['study_plan_id' => 3]);
        $direct = ['course_code' => '02204499', 'subject_id' => 11, 'subject_version' => 65];
        $elective = ['course_code' => '01361101', 'subject_id' => 12, 'subject_version' => 65];
        $ambiguous = ['course_code' => '01355108', 'subject_id' => 13, 'subject_version' => 63];
        $slot = ['requirement_unit' => 'credit'];
        $files = Storage::disk('local');
        $files->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [
            [...$slot, ...$direct],
            [...$slot, 'course_code' => 'FREE', 'courses' => [$elective, $ambiguous]],
            [...$slot, 'course_code' => '013xxxxx', 'courses' => [$elective, [...$ambiguous, 'subject_id' => 14, 'subject_version' => 66]]],
        ]]));
        $files->put('data/enrollments_not_pass/1.json', json_encode(array_map(
            fn (array $course): array => ['course_code' => $course['course_code'], 'grade_letter' => 'F', 'enrollment_type' => 'credit'],
            [$direct, $elective, $ambiguous],
        )));

        $pending = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()->json('data.off_plan_students.0.pending_courses');
        $courses = array_column($pending, null, 'course_code');
        $this->assertSame(11, $courses['02204499']['subject_id']);
        $this->assertSame(12, $courses['01361101']['subject_id']);
        $this->assertSame(65, $courses['01361101']['subject_version']);
        $this->assertArrayNotHasKey('subject_id', $courses['01355108']);
    }

    public function test_dashboard_compares_internship_hours_with_the_plan_and_keeps_other_pending_courses(): void
    {
        $files = Storage::disk('local');
        $this->mock(CmisApi::class)->shouldReceive('getCurriculumCategories')->atLeast()->once()->with(3)->andReturn([
            'data' => [['curriculum_structure_node_id' => 99, 'requirement_unit' => 'hours', 'children' => [
                ['curriculum_structure_node_id' => 99, 'is_pool_subject' => true]]]],
        ]);
        $training = ['course_code' => 'FIELD-01', 'curriculum_structure_node_id' => 99, 'course_name' => 'หมวดการฝึกงาน', 'plan_study_period' => 'ปีที่ 1 ภาคต้น',
            'plan_study_year' => 1, 'plan_semester_order' => 1, 'enrollment_type' => 'credit', 'credit' => 240];
        $pending = ['course_code' => '-', 'course_name' => $training['course_name'], 'study_period' => $training['plan_study_period'],
            'credit' => 240, 'enrollment_type' => 'credit', 'grade_letter' => null];
        $failed = ['course_code' => '01420114', 'grade_letter' => 'F', 'enrollment_type' => 'credit', 'credit' => 3];
        $attempt = ['course_code' => 'FIELD-01', 'enrollment_type' => 'hour', 'grade_letter' => 'P', 'credit' => 120,
            'academic_year' => 2022, 'study_year' => 1, 'semester_order' => 1];
        $files->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [$training]]));
        $files->put('data/enrollments_not_pass/1.json', json_encode([$pending, $failed]));
        $files->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [$attempt, $attempt]]));
        $headers = $this->headersFor(['teacher'], 'teacher', 'fengone');
        $student = $this->getJson(self::URL, $headers)->assertOk()->json('data.off_plan_students.0');
        $byCourse = array_column($student['pending_courses'], null, 'course_code');
        $this->assertSame('hour', $byCourse['FIELD-01']['enrollment_type']);
        $this->assertEquals(120, $byCourse['FIELD-01']['credit']);
        $this->assertEquals(3, $student['pending_credits']);

        $files->put('data/grade_attempts/1.json', json_encode(['grade_attempts' => [$attempt,
            [...$attempt, 'credit' => 240, 'grade_letter' => 'W'],
            [...$attempt, 'semester_order' => 2, 'credit' => 240]]]));
        $student = $this->getJson(self::URL, $headers)->assertOk()->json('data.off_plan_students.0');
        $this->assertSame([$failed], $student['pending_courses']);
        $this->assertEquals(120, $this->termStudents(2022, 1)[0]['pending_courses'][0]['credit']);
        $this->assertSame('on_plan', $this->termStudents(2022, 2)[0]['plan_status']);
        $files->put('data/enrollments_not_pass/1.json', json_encode([$pending]));
        $this->getJson(self::URL.'/gpax/range_3_25_4_00', $headers)->assertOk()->assertJsonPath('data.students.0.plan_status', 'on_plan');
    }

    public function test_dashboard_keeps_units_separate_and_counts_each_passed_course_once(): void
    {
        $slot = ['plan_study_year' => 1, 'plan_semester_order' => 1, 'credit' => 3];
        $slots = [];
        foreach (['D' => 'days', 'W' => 'weeks', 'C' => 'courses', 'H' => 'hours', 'A' => 'credits', 'U' => 'unrecognized'] as $code => $unit) {
            $slots[] = [...$slot, 'course_code' => $code, 'requirement_unit' => $unit,
                'courses' => $code === 'C' ? [['course_code' => 'C1'], ['course_code' => 'C2']] : []];
        }
        $result = ['study_year' => 1, 'academic_year' => 2022, 'semester_order' => 1, 'grade_letter' => 'P', 'credit' => 1];
        $attempts = [];
        foreach (['D' => 'day', 'W' => 'weeks', 'C1' => 'credit', 'C2' => 'credit', 'H' => 'day', 'A' => 'audit'] as $code => $unit) {
            $attempts[] = [...$result, 'course_code' => $code, 'enrollment_type' => $unit];
        }
        $attempts[] = [...$result, 'course_code' => 'C1', 'enrollment_type' => 'credit', 'credit' => 6];
        $files = Storage::disk('local');
        $files->put('data/study_plan/1.json', json_encode(['data' => $slots]));
        $files->put('data/grade_attempts/1.json', json_encode($attempts));
        $files->put('data/enrollments_not_pass/1.json', '[]');
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data');
        foreach ([$data['off_plan_students'][0], $this->termStudents(2022, 1)[0]] as $student) {
            $this->assertSame(4, $student['pending_count']);
            $this->assertEquals(3, $student['pending_credits']);
            $this->assertEquals(['D' => 2, 'W' => 2, 'C' => 1, 'A' => 3], array_column($student['pending_courses'], 'credit', 'course_code'));
            $this->assertEqualsCanonicalizing(['H', 'U'], array_column($student['unassessed_courses'], 'course_code'));
        }
        $this->assertCount(1, $data['unit_review_students']);
    }

    public function test_dashboard_reuses_only_verified_units_of_the_same_plan_and_refreshes_after_recovery(): void
    {
        $cmis = $this->mock(CmisApi::class);
        $calls = 0;
        $online = true;
        $unit = 'hours';
        $cmis->shouldReceive('getCurriculumCategories')->andReturnUsing(function () use (&$calls, &$online, &$unit) {
            $calls++;
            if (! $online) {
                throw new \RuntimeException('CMIS offline');
            }

            return ['data' => [['curriculum_structure_node_id' => 27, 'requirement_unit' => $unit]]];
        });
        $slot = ['curriculum_structure_node_id' => 27, 'enrollment_type' => 'credit'];
        $unavailable = false;
        $this->assertSame('hour', (new AdvisorPlanUnits($cmis))->forSlot($slot, 3, $unavailable));
        $online = false;
        $offline = new AdvisorPlanUnits($cmis);
        $this->assertSame('hour', $offline->forSlot($slot, 3, $unavailable));
        $this->assertFalse($unavailable);
        $this->assertNull($offline->forSlot(['curriculum_structure_node_id' => 28], 3, $unavailable));
        $this->assertTrue($unavailable);
        $unavailable = false;
        $this->assertNull($offline->forSlot($slot, 4, $unavailable));
        $this->assertTrue($unavailable);
        $this->assertSame(3, $calls);

        $online = true;
        $unit = 'days';
        $this->assertSame('day', (new AdvisorPlanUnits($cmis))->forSlot($slot, 3));
        $online = false;
        $this->travel(1)->day();
        $this->assertSame('day', (new AdvisorPlanUnits($cmis))->forSlot($slot, 3));
    }

    public function test_offline_current_status_uses_the_import_and_past_terms_require_their_own_evidence(): void
    {
        $this->mock(CmisApi::class)->shouldReceive('getCurriculumCategories')->andThrow(new \RuntimeException('CMIS offline'));
        $files = Storage::disk('local');
        $slot = ['course_code' => 'LAB', 'course_name' => 'Lab', 'plan_study_year' => 1, 'plan_semester_order' => 1,
            'curriculum_structure_node_id' => 27, 'enrollment_type' => 'credit', 'credit' => 10];
        $attempt = ['study_year' => 1, 'academic_year' => 2022, 'semester_order' => 1,
            'course_code' => 'LAB', 'enrollment_type' => 'day', 'credit' => 10, 'grade_letter' => 'P'];
        $files->put('data/study_plan/1.json', json_encode(['curriculum_plan_id' => 3, 'data' => [$slot]]));
        $files->put('data/grade_attempts/1.json', json_encode([$attempt]));
        $files->put('data/enrollments_not_pass/1.json', json_encode([['course_code' => 'LAB', 'credit' => 10, 'enrollment_type' => 'credit']]));
        $headers = $this->headersFor(['teacher'], 'teacher', 'fengone');
        $data = $this->getJson(self::URL, $headers)->assertOk()->json('data');
        $this->assertSame(['on_plan' => 0, 'off_plan' => 1, 'unknown' => 7], $data['plan_status']);
        $this->assertSame('imported_plan_result', $data['blocks']['plan_status']['reason']);
        $this->assertSame('LAB', $data['off_plan_students'][0]['pending_courses'][0]['course_code']);
        $this->assertNull($data['off_plan_students'][0]['pending_courses'][0]['credit']);
        $this->getJson(self::URL.'/gpax/range_3_25_4_00', $headers)->assertOk()->assertJsonPath('data.students.0.plan_status', 'off_plan');
        $files->put('data/enrollments_not_pass/1.json', '[]');
        $this->getJson(self::URL, $headers)->assertOk()->assertJsonPath('data.plan_status.on_plan', 1);
        $this->assertSame('curriculum_unavailable', $this->termStudents(2022, 1)[0]['plan_status']);

        $files->put('data/study_plan/1.json', json_encode(['data' => [[...$slot, 'effective_unit' => 'hours']]]));
        $files->put('data/grade_attempts/1.json', json_encode([[...$attempt, 'enrollment_type' => 'hour', 'credit' => 5],
            [...$attempt, 'semester_order' => 2]]));
        $this->assertNull($this->termStudents(2022, 1)[0]['pending_courses'][0]['resolved']);
        $this->assertSame('unknown', $this->termStudents(2022, 2)[0]['plan_status']);
    }

    public function test_gpax_roster_matches_each_current_range_and_uses_each_students_grade_term(): void
    {
        $headers = $this->headersFor(['teacher'], 'teacher', 'fengone');
        Storage::disk('local')->put('data/enrollments_not_pass/4.json', '[]');
        Storage::disk('local')->put('data/enrollments_not_pass/5.json', '[{"grade_letter":"F"}]');
        Storage::disk('local')->put('data/grade_attempts/4.json', '[{"academic_year":2023,"semester_order":1,"grade_letter":"B"}]');
        foreach ([
            'range_3_25_4_00' => ['1'], 'range_2_00_3_24' => ['2', '3'],
            'range_1_75_1_99' => ['4', '5'], 'range_0_00_1_74' => ['6', '7'], 'no_gpax' => ['8'],
        ] as $range => $codes) {
            $students = $this->getJson(self::URL.'/gpax/'.$range.'?teacher_id=fengtwo', $headers)->assertOk()->json('data.students');
            $this->assertEqualsCanonicalizing($codes, array_column($students, 'student_code'));
            $byCode = array_column($students, null, 'student_code');
            if ($range === 'range_1_75_1_99') {
                $this->assertSame('on_plan', $byCode['4']['plan_status']);
                $this->assertSame(2023, $byCode['4']['latest_grade_term']['academic_year']);
                $this->assertSame('off_plan', $byCode['5']['plan_status']);
                $this->assertNull($byCode['5']['latest_grade_term']);
            }
            if ($range === 'no_gpax') {
                $this->assertSame('unknown', $byCode['8']['plan_status']);
                $this->assertNull($byCode['8']['current_gpax']);
            }
        }
        $this->getJson(self::URL.'/gpax/invalid', $headers)->assertNotFound();
    }

    public function test_teacher_cannot_read_another_advisor_through_the_query(): void
    {
        $data = $this->getJson(
            self::URL.'?teacher_id=fengtwo',
            $this->headersFor(['teacher'], 'teacher', 'fengone'),
        )->assertOk()->json('data');

        $this->assertSame('fengone', $data['teacher_id']);
        $this->assertSame(10, $data['totals']['all']);
    }

    public function test_entry_years_are_sorted_with_their_own_counts(): void
    {
        $years = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data.by_entry_year');

        $this->assertSame([2019, 2021, 2022, 2023], array_column($years, 'entry_year'));

        $byYear = array_column($years, null, 'entry_year');
        $this->assertSame(1, $byYear[2019]['graduated']);
        $this->assertSame(1, $byYear[2021]['retired']);
        $this->assertSame(3, $byYear[2022]['studying']);
        $this->assertSame(5, $byYear[2023]['studying']);
        $this->assertSame(1, $byYear[2022]['gpax']['range_3_25_4_00']);
        $this->assertSame(1, $byYear[2023]['gpax']['no_gpax']);
        $this->assertSame(0, $byYear[2019]['gpax']['range_3_25_4_00']);
    }

    public function test_graduated_students_get_their_own_gpax_ranges_by_cohort(): void
    {
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data');

        $this->assertSame(
            [
                'range_3_25_4_00' => 1,
                'range_2_00_3_24' => 0,
                'range_1_75_1_99' => 0,
                'range_0_00_1_74' => 0,
                'no_gpax' => 0,
            ],
            $data['graduated_gpax'],
        );

        $byYear = array_column($data['by_entry_year'], null, 'entry_year');

        $this->assertSame(1, $byYear[2019]['graduated_gpax']['range_3_25_4_00']);
        $this->assertSame(0, $byYear[2022]['graduated_gpax']['range_3_25_4_00']);
        // The retired student (1.00) is in neither GPAX split.
        $this->assertSame(0, array_sum($byYear[2021]['graduated_gpax']));
        $this->assertSame(0, array_sum($byYear[2021]['gpax']));
    }

    public function test_studying_students_are_counted_by_study_year(): void
    {
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data');

        $this->assertSame(
            [
                ['study_year' => 1, 'count' => 2],
                ['study_year' => 2, 'count' => 2],
                ['study_year' => 3, 'count' => 2],
                ['study_year' => 4, 'count' => 2],
            ],
            $data['studying_by_study_year'],
        );
    }

    public function test_data_quality_counts_zero_and_missing_gpax_of_studying_and_graduated_students(): void
    {
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $data['data_quality']['gpax_zero']);
        $this->assertSame(1, $data['data_quality']['gpax_missing']);
        $this->assertCount(2, $data['data_quality']['students']);
    }

    public function test_plan_status_comes_from_the_courses_of_the_plan_not_passed_yet(): void
    {
        // Students 1-3 were studying in 2022, 4-8 in 2023 (all of fengone).
        Storage::disk('local')->put('data/enrollments_not_pass/1.json', '[]');
        Storage::disk('local')->put(
            'data/enrollments_not_pass/2.json',
            json_encode([['course_code' => '01204111', 'course_name' => 'Programming']]),
        );
        Storage::disk('local')->put('data/enrollments_not_pass/3.json', '[]');
        // The graduated student is not a studying student: ignored.
        Storage::disk('local')->put(
            'data/enrollments_not_pass/9.json',
            json_encode([['course_code' => '01204999']]),
        );

        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data');

        $this->assertSame(
            ['on_plan' => 2, 'off_plan' => 1, 'unknown' => 5],
            $data['plan_status'],
        );
        $this->assertSame(['available' => true, 'reason' => null], $data['blocks']['plan_status']);

        $byYear = array_column($data['by_entry_year'], null, 'entry_year');

        $this->assertSame(['on_plan' => 2, 'off_plan' => 1, 'unknown' => 0], $byYear[2022]['plan']);
        $this->assertSame(['on_plan' => 0, 'off_plan' => 0, 'unknown' => 5], $byYear[2023]['plan']);
        $this->assertSame(['on_plan' => 0, 'off_plan' => 0, 'unknown' => 0], $byYear[2019]['plan']);
    }

    public function test_a_student_code_that_is_not_digits_is_never_read_as_a_path(): void
    {
        $this->insertSchoolStudent([
            'student_code' => '../1', 'teacher_id' => 'fengthree', 'teacher_full_name' => 'อาจารย์สาม',
            'student_status_id' => 1, 'entry_year' => 2022, 'study_year' => 1, 'gpax' => 3.00,
        ]);
        // data/enrollments_not_pass/../1.json would be data/1.json.
        Storage::disk('local')->put('data/1.json', json_encode([['course_code' => 'x']]));

        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengthree'))
            ->assertOk()
            ->json('data');

        $this->assertSame(['on_plan' => 0, 'off_plan' => 0, 'unknown' => 1], $data['plan_status']);
    }

    public function test_a_damaged_plan_file_counts_as_unknown(): void
    {
        Storage::disk('local')->put('data/enrollments_not_pass/1.json', '{not json');

        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data');

        $this->assertSame(['on_plan' => 0, 'off_plan' => 0, 'unknown' => 8], $data['plan_status']);
    }

    public function test_unfinished_blocks_are_reported_as_unavailable_with_a_reason(): void
    {
        $blocks = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))
            ->assertOk()
            ->json('data.blocks');

        // No grade import in this test: no student can be compared with a plan.
        $this->assertSame(
            ['available' => false, 'reason' => 'grade_import_required'],
            $blocks['plan_status'],
        );
        $this->assertSame(['plan_status'], array_keys($blocks));
    }

    public function test_the_overview_leaves_the_term_history_to_its_own_endpoints(): void
    {
        $data = $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data');
        foreach (['gpa_by_study_year', 'academic_terms', 'history_coverage'] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }
        $history = $this->history();
        $this->assertSame(['gpa_by_study_year', 'academic_terms', 'history_coverage'], array_keys($history));
        $this->assertSame([], $this->termStudents(1900, 1));
    }

    public function test_admin_gets_the_advisor_list_and_the_chosen_advisor(): void
    {
        $headers = $this->headersFor(['admin'], 'admin', 'mock-admin');

        $first = $this->getJson(self::URL, $headers)->assertOk()->json('data');

        // Sorted by Thai name: อาจารย์สอง (ส) comes before อาจารย์หนึ่ง (ห).
        $this->assertSame(
            [
                ['teacher_id' => 'fengtwo', 'teacher_full_name' => 'อาจารย์สอง', 'student_count' => 2],
                ['teacher_id' => 'fengone', 'teacher_full_name' => 'อาจารย์หนึ่ง', 'student_count' => 10],
            ],
            $first['advisors'],
        );
        $this->assertSame('fengtwo', $first['teacher_id']);
        $this->assertSame(2, $first['totals']['all']);

        $chosen = $this->getJson(self::URL.'?teacher_id=fengone', $headers)->assertOk()->json('data');

        $this->assertSame('fengone', $chosen['teacher_id']);
        $this->assertSame(10, $chosen['totals']['all']);
        $this->assertSame(8, $chosen['totals']['studying']);
    }

    public function test_unknown_advisor_gets_zero_counts(): void
    {
        $data = $this->getJson(
            self::URL.'?teacher_id=nobody',
            $this->headersFor(['admin'], 'admin', 'mock-admin'),
        )->assertOk()->json('data');

        $this->assertSame(0, $data['totals']['all']);
        $this->assertSame([], $data['by_entry_year']);
    }

    public function test_student_and_anonymous_requests_are_refused(): void
    {
        foreach ([self::URL, self::HISTORY_URL, self::HISTORY_URL.'/2022/1'] as $url) {
            $this->getJson($url)->assertUnauthorized();
            $this->getJson($url, $this->headersFor(['student'], 'student', '6400000001'))
                ->assertForbidden();
        }
    }

    public function test_teacher_token_without_nontri_id_is_refused(): void
    {
        $this->getJson(self::URL, $this->headersFor(['teacher'], 'teacher', null))
            ->assertForbidden();
    }

    /** GPA by study year and the term counts of the teacher fengone. */
    private function history(): array
    {
        return $this->getJson(self::HISTORY_URL, $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data');
    }

    /** The students of a term of the teacher fengone. */
    private function termStudents(int $year, int $semester): array
    {
        return $this->getJson(self::HISTORY_URL."/{$year}/{$semester}", $this->headersFor(['teacher'], 'teacher', 'fengone'))->assertOk()->json('data.students');
    }

    private function insertStudent(
        string $code,
        ?string $teacherId,
        ?string $teacherName,
        int $statusId,
        int $entryYear,
        ?float $gpax,
        ?int $studyYear = null,
    ): void {
        $this->insertSchoolStudent([
            'student_code' => $code,
            'teacher_id' => $teacherId,
            'teacher_full_name' => $teacherName,
            'student_status_id' => $statusId,
            'entry_year' => $entryYear,
            'study_year' => $studyYear,
            'gpax' => $gpax,
        ]);
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, string>
     */
    private function headersFor(array $roles, string $currentRole, ?string $nontriId, ?int $departmentId = null): array
    {
        $claims = [
            'role' => $roles,
            'current_role' => $currentRole,
            'name' => 'Tester',
            'iat' => time(),
            'exp' => time() + 3600,
        ];

        if ($nontriId !== null) {
            $claims['nontri_id'] = $nontriId;
        }
        if ($departmentId !== null) {
            $claims['department_id'] = $departmentId;
        }

        return ['Authorization' => 'Bearer '.app(JwtIssuer::class)->issue($claims)];
    }
}
