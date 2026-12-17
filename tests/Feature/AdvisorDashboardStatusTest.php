<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\ReadsEducationDashboardData;
use Tests\TestCase;

/**
 * The extra facts the two dashboards show next to the plan status: how far the
 * grades of a student go, who is past the length of their study plan, and who
 * has no result in a term.
 */
class AdvisorDashboardStatusTest extends TestCase
{
    use BuildsSchoolRecords;
    use ReadsEducationDashboardData;
    use RefreshDatabase;

    private const ADVISOR_URL = 'http://localhost/api/students/advisor-summary';

    private const DEPARTMENT_URL = 'http://localhost/api/students/department-dashboard';

    /** @var array<string, int> student code => id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->readDashboardsFromEducation();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true, 'mock_login.enabled' => true]);
        $this->seedMasterData();

        // A two-year plan with one course in the first term.
        Storage::disk('local')->put('data/study_plan/1001.json', json_encode(['curriculum_plan_id' => 3, 'data' => [
            ['course_code' => '00000001', 'course_name' => 'First', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1],
            ['course_code' => '00000002', 'course_name' => 'Last', 'credit' => 3, 'plan_study_year' => 2, 'plan_semester_order' => 2],
        ]]));
        foreach (['1002', '1003', '1004', '1005', '1006'] as $code) {
            Storage::disk('local')->put("data/study_plan/{$code}.json", Storage::disk('local')->get('data/study_plan/1001.json'));
        }

        // Current: results up to 2023 first term.
        $this->student('1001', entryYear: 2023, studyYear: 1);
        $this->results('1001', [[2023, 1]]);
        // Stopped: last results 2022 second term, past the two years of the plan.
        $this->student('1002', entryYear: 2021, studyYear: 3);
        $this->results('1002', [[2022, 1], [2022, 2]]);
        Storage::disk('local')->put('data/enrollments_not_pass/'.$this->ids['1002'].'.json', json_encode([
            ['course_code' => '00000002', 'course_name' => 'Last', 'credit' => 3, 'grade_letter' => 'F'],
        ]));
        // Never had a result.
        $this->student('1003', entryYear: 2022, studyYear: 2);
        // Admitted after the term that is checked.
        $this->student('1004', entryYear: 2024, studyYear: 1);
        // Graduated and retired students are not followed up.
        $this->student('1005', entryYear: 2021, studyYear: 4, statusId: 2);
        $this->student('1006', entryYear: 2021, studyYear: 3, statusId: 3);
    }

    public function test_overview_says_how_far_each_student_was_assessed_and_who_is_over_duration(): void
    {
        $data = $this->getData(self::ADVISOR_URL);

        $roster = collect($data['by_entry_year'])->flatMap(fn (array $year) => $year['students'])->keyBy('student_code');
        $this->assertSame('2565 ภาคปลาย', $roster['1002']['latest_grade_term']['term_label']);
        $this->assertSame('off_plan', $roster['1002']['plan_status']);
        $this->assertNull($roster['1003']['latest_grade_term']);
        $this->assertSame('unknown', $roster['1003']['plan_status']);
        $this->assertTrue($roster['1002']['over_duration']);
        $this->assertFalse($roster['1001']['over_duration']);
        $this->assertFalse($roster['1003']['over_duration']);
        // Only students who are studying are assessed.
        $this->assertArrayNotHasKey('over_duration', $roster['1005']);
        $this->assertSame(1, $data['over_duration_count']);
        $this->assertTrue($data['off_plan_students'][0]['over_duration']);
    }

    public function test_off_plan_students_say_why_they_should_be_followed_up_first(): void
    {
        // Below 2.00 and past the plan; exactly 2.00; a real 0.00; a 0.00 because nothing was graded yet.
        foreach (['2001' => [1.78, 3], '2002' => [2.00, 1], '2003' => [0.00, 1], '2004' => [0.00, 1]] as $code => [$gpax, $studyYear]) {
            $this->student((string) $code, entryYear: 2023, studyYear: $studyYear, gpax: $gpax);
            Storage::disk('local')->put('data/enrollments_not_pass/'.$this->ids[$code].'.json', json_encode([['course_code' => '00000001', 'credit' => 3, 'grade_letter' => 'F']]));
        }
        Storage::disk('local')->put('data/study_plan/2001.json', Storage::disk('local')->get('data/study_plan/1001.json'));
        $this->results('2003', [[2023, 1]], grade: 'F', point: 0);
        $this->results('2004', [[2023, 1]], grade: 'W', point: null);

        $reasons = array_column($this->getData(self::ADVISOR_URL)['off_plan_students'], 'follow_up_reasons', 'student_code');

        $this->assertSame(['low_gpax', 'over_duration'], $reasons['2001']);
        $this->assertSame([], $reasons['2002']);
        $this->assertSame(['low_gpax'], $reasons['2003']);
        $this->assertSame([], $reasons['2004']);
        // Over the plan with a good GPAX.
        $this->assertSame(['over_duration'], $reasons['1002']);
    }

    public function test_department_counts_who_to_follow_up_first_per_advisor_with_the_same_rule_as_the_list(): void
    {
        // 1002 is over duration and off plan; 2001 is off plan with a low GPAX under another advisor.
        $this->student('2001', entryYear: 2023, studyYear: 1, gpax: 1.50);
        DB::table('students')->where('student_code', '2001')->update(['teacher_id' => 'fengtwo', 'teacher_full_name' => 'อาจารย์สอง']);
        Storage::disk('local')->put('data/enrollments_not_pass/'.$this->ids['2001'].'.json', json_encode([['course_code' => '00000001', 'credit' => 3, 'grade_letter' => 'F']]));

        $data = $this->getData(self::DEPARTMENT_URL, ['teacher', 'department_head']);

        $breakdown = array_column($data['advisor_breakdown'], 'follow_up', 'teacher_id');
        $this->assertSame(1, $breakdown['fengone']);
        $this->assertSame(1, $breakdown['fengtwo']);
        $listed = array_filter($data['off_plan_students'], fn (array $student): bool => $student['follow_up_reasons'] !== []);
        $this->assertSame(array_sum($breakdown), count($listed));
    }

    public function test_only_the_department_rosters_name_the_admission_channel(): void
    {
        $channel = DB::table('admission_channels')->where('id', 1)->value('channel_name');
        $rosterOf = fn (array $data) => collect($data['by_entry_year'])->flatMap(fn (array $year) => $year['students'])->keyBy('student_code');

        $department = $rosterOf($this->getData(self::DEPARTMENT_URL, ['teacher', 'department_head']));

        // Studying and graduated alike: the cohort chart counts both.
        $this->assertSame($channel, $department['1001']['admission_channel']);
        $this->assertSame($channel, $department['1005']['admission_channel']);
        $this->assertArrayNotHasKey('admission_channel', $rosterOf($this->getData(self::ADVISOR_URL))['1001']);
    }

    public function test_gpax_roster_marks_students_over_duration(): void
    {
        $students = $this->getData(self::ADVISOR_URL.'/gpax/range_2_00_3_24')['students'];

        $this->assertSame(
            ['1001' => false, '1002' => true, '1003' => false, '1004' => false],
            collect($students)->sortBy('student_code')->pluck('over_duration', 'student_code')->all(),
        );
    }

    public function test_each_regular_term_counts_studying_students_without_a_result(): void
    {
        $this->results('1001', [[2023, 1], [2023, 3]]);

        $terms = collect($this->getData(self::ADVISOR_URL.'/history')['academic_terms'])->keyBy('term_label');

        // 2565 ภาคต้น: 1003 (never had a result). 1001 and 1004 had not been admitted yet.
        $this->assertSame(1, $terms['2565 ภาคต้น']['no_result_count']);
        // 2566 ภาคต้น: 1002 stopped and 1003 never had a result.
        $this->assertSame(2, $terms['2566 ภาคต้น']['no_result_count']);
        // Most students do not take the summer term.
        $this->assertNull($terms['2566 ภาคฤดูร้อน']['no_result_count']);
    }

    public function test_missing_list_shows_the_latest_term_and_the_courses_still_outstanding(): void
    {
        $students = collect($this->getData(self::ADVISOR_URL.'/history/2023/1/missing')['students'])->keyBy('student_code');

        $this->assertEqualsCanonicalizing(['1002', '1003'], $students->keys()->all());
        $this->assertSame('2565 ภาคปลาย', $students['1002']['latest_grade_term']['term_label']);
        $this->assertSame(['00000002'], array_column($students['1002']['pending_courses'], 'course_code'));
        $this->assertSame(1, $students['1002']['pending_count']);
        $this->assertTrue($students['1002']['over_duration']);
        $this->assertSame('off_plan', $students['1002']['plan_status']);
        $this->assertNull($students['1003']['latest_grade_term']);
        $this->assertSame('unknown', $students['1003']['plan_status']);
        $this->assertSame([], $this->getData(self::ADVISOR_URL.'/history/2023/3/missing')['students']);
    }

    public function test_department_missing_list_names_the_advisor_and_needs_the_department_head(): void
    {
        $url = self::DEPARTMENT_URL.'/history/2023/1/missing';

        $students = $this->getData($url, ['teacher', 'department_head'])['students'];

        $this->assertEqualsCanonicalizing(['1002', '1003'], array_column($students, 'student_code'));
        $this->assertSame('อาจารย์หนึ่ง', $students[0]['advisor_name']);
        $this->getJson($url, $this->headers(['teacher']))->assertForbidden();
    }

    public function test_data_quality_lists_the_students_behind_the_gpax_warning(): void
    {
        // A studying and a graduated student at 0.00, one without a GPAX, and a retired one who is not counted.
        $this->student('2001', entryYear: 2023, studyYear: 1, gpax: 0.00);
        $this->student('2002', entryYear: 2021, studyYear: 4, statusId: 2, gpax: 0.00);
        $this->student('2003', entryYear: 2021, studyYear: 3, statusId: 3, gpax: 0.00);
        DB::table('students')->where('student_code', '1003')->update(['gpax' => null]);

        $quality = $this->getData(self::ADVISOR_URL)['data_quality'];
        $listed = array_column($quality['students'], null, 'student_code');

        $this->assertSame(2, $quality['gpax_zero']);
        $this->assertSame(1, $quality['gpax_missing']);
        $this->assertEqualsCanonicalizing(['1003', '2001', '2002'], array_column($quality['students'], 'student_code'));
        $this->assertSame('graduated', $listed['2002']['status']);
        $this->assertNull($listed['1003']['current_gpax']);
        $this->assertArrayNotHasKey('advisor_name', $listed['2001']);

        $department = $this->getData(self::DEPARTMENT_URL, ['teacher', 'department_head'])['data_quality']['students'];
        $this->assertSame('อาจารย์หนึ่ง', array_column($department, 'advisor_name', 'student_code')['2001']);
    }

    private function student(string $code, int $entryYear, int $studyYear, int $statusId = 1, float $gpax = 3.00): void
    {
        $this->ids[$code] = $this->insertStudent([
            'student_code' => $code, 'teacher_id' => 'fengone', 'teacher_full_name' => 'อาจารย์หนึ่ง',
            'student_status_id' => $statusId, 'entry_year' => $entryYear, 'study_year' => $studyYear,
            'gpax' => $gpax, 'study_plan_id' => 3,
        ]);
    }

    /** @param list<array{int, int}> $periods academic year and semester */
    private function results(string $code, array $periods, string $grade = 'A', ?int $point = 4): void
    {
        Storage::disk('local')->put('data/grade_attempts/'.$this->ids[$code].'.json', json_encode(['grade_attempts' => array_map(
            fn (array $period): array => [
                'academic_year' => $period[0], 'semester_order' => $period[1], 'study_year' => 1,
                'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3,
                'grade_letter' => $grade, 'grade_point' => $point,
            ],
            $periods,
        )]));
    }

    private function getData(string $url, array $roles = ['teacher']): array
    {
        return $this->getJson($url, $this->headers($roles))->assertOk()->json('data');
    }

    private function headers(array $roles): array
    {
        return ['Authorization' => 'Bearer '.app(JwtIssuer::class)->issue([
            'role' => $roles, 'current_role' => 'teacher', 'name' => 'Tester', 'nontri_id' => 'fengone',
            'department_id' => 1, 'iat' => time(), 'exp' => time() + 3600,
        ])];
    }
}
