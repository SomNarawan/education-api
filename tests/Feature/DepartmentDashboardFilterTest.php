<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\ReadsEducationDashboardData;
use Tests\TestCase;

/**
 * The department dashboard filters: the calendar that says which term it is
 * now, the curriculum that says which students are shown, and the term the
 * page looks back at.
 */
class DepartmentDashboardFilterTest extends TestCase
{
    use BuildsSchoolRecords;
    use ReadsEducationDashboardData;
    use RefreshDatabase;

    private const URL = 'http://localhost/api/students/department-dashboard';

    /** @var array<string, int> student code => id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->readDashboardsFromEducation();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true, 'mock_login.enabled' => true,
            'cmis.url' => 'http://cmis.test']);
        $this->seedMasterData();
        $this->travelTo('2026-12-13');

        Http::fake(['*curriculums/all*' => Http::response(['data' => [
            ['id' => 4, 'code' => 'CUR-THAI', 'department_name_th' => 'วิศวกรรมคอมพิวเตอร์', 'revision_year' => 2022, 'level' => 'bachelor', 'is_international' => false],
            ['id' => 8, 'code' => 'CUR-INTER', 'department_name_th' => 'วิศวกรรมซอฟต์แวร์', 'revision_year' => 2020, 'level' => 'master', 'is_international' => true],
        ]]), '*' => Http::response([], 503)]);

        $term = fn (string $code, string $curriculum, string $start, string $end) => compact('code', 'curriculum') + ['startDate' => $start, 'endDate' => $end];
        Storage::disk('local')->put('data/academic_calendars/2026.json', json_encode(['academicYear' => 2026, 'terms' => [
            $term('first', 'thai', '2026-06-22', '2026-11-02'),
            $term('second', 'thai', '2026-11-23', '2027-03-29'),
            $term('first', 'international', '2026-08-03', '2026-12-14'),
        ]]));

        foreach (['3001', '3002', '3003'] as $code) {
            Storage::disk('local')->put("data/study_plan/{$code}.json", json_encode(['curriculum_plan_id' => 3, 'data' => [
                ['course_code' => '00000001', 'course_name' => 'First', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1],
            ]]));
        }

        // Failed the course in 2022 and passed it a year later.
        $this->student('3001', curriculumId: 4, attempts: [[2022, 1, 'F', 0], [2023, 1, 'A', 4]]);
        // Graduated since; studied in 2022.
        $this->student('3002', curriculumId: 4, attempts: [[2022, 1, 'A', 4]], statusId: 2);
        // An international student.
        $this->student('3003', curriculumId: 8, attempts: [[2023, 1, 'B', 3]]);
    }

    public function test_options_name_the_curricula_of_the_department_and_the_current_term_of_each_calendar(): void
    {
        $options = $this->getData(self::URL.'/options');

        $term = fn (int $semester, string $start, string $end) => ['academic_year' => 2026, 'semester_order' => $semester, 'start_date' => $start, 'end_date' => $end];
        $this->assertSame([
            ['key' => 'thai', 'current_term' => ['academic_year' => 2026, 'semester_order' => 2],
                'terms' => [$term(1, '2026-06-22', '2026-11-02'), $term(2, '2026-11-23', '2027-03-29')]],
            ['key' => 'international', 'current_term' => ['academic_year' => 2026, 'semester_order' => 1],
                'terms' => [$term(1, '2026-08-03', '2026-12-14')]],
        ], $options['calendars']);
        $this->assertSame('2026-12-13', $options['today']);
        $this->assertSame([
            ['id' => 4, 'name' => 'วิศวกรรมคอมพิวเตอร์', 'revision_year' => 2022, 'calendar' => 'thai'],
            ['id' => 8, 'name' => 'วิศวกรรมซอฟต์แวร์ (ปริญญาโท)', 'revision_year' => 2020, 'calendar' => 'international'],
        ], $options['curricula']);
    }

    public function test_the_calendar_and_the_curriculum_choose_the_students(): void
    {
        $codes = fn (string $query) => collect($this->getData(self::URL.$query)['by_entry_year'])
            ->flatMap(fn (array $year) => $year['students'])->pluck('student_code')->sort()->values()->all();

        $this->assertSame(['3001', '3002', '3003'], $codes(''));
        $this->assertSame(['3001', '3002'], $codes('?calendar=thai'));
        $this->assertSame(['3003'], $codes('?calendar=international'));
        $this->assertSame(['3003'], $codes('?calendar=international&curriculum_id=8'));
        $this->assertSame([], $codes('?calendar=thai&curriculum_id=8'));

        $history = $this->getData(self::URL.'/history?calendar=international');
        $this->assertSame(['2566 ภาคต้น'], array_column($history['academic_terms'], 'term_label'));
    }

    public function test_current_term_uses_the_thai_calendar_date_without_changing_the_app_timezone(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo('2026-11-22 18:00:00 UTC');

        $options = $this->getData(self::URL.'/options');

        $this->assertSame('2026-11-23', $options['today']);
        $this->assertSame(['academic_year' => 2026, 'semester_order' => 2], $options['calendars'][0]['current_term']);
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_an_earlier_term_shows_the_students_with_results_then_as_they_were(): void
    {
        $data = $this->getData(self::URL.'?academic_year=2022&semester=1');

        $roster = collect($data['by_entry_year'])->flatMap(fn (array $year) => $year['students'])->keyBy('student_code');
        $this->assertEqualsCanonicalizing(['3001', '3002'], array_column($roster->all(), 'student_code'));
        $this->assertSame(2, $data['totals']['studying']);
        $this->assertSame(['on_plan' => 1, 'off_plan' => 1, 'unknown' => 0], $data['plan_status']);
        // GPAX and study year of that term, not of today.
        $this->assertEquals(0, $roster['3001']['current_gpax']);
        $this->assertSame(1, $roster['3001']['study_year']);
        $this->assertSame(1, $roster['3001']['term_study_year']);
        $this->assertSame('2565 ภาคต้น', $roster['3001']['latest_grade_term']['term_label']);
        $this->assertSame(['3001'], array_column($data['off_plan_students'], 'student_code'));
        $this->assertSame(['low_gpax'], $data['off_plan_students'][0]['follow_up_reasons']);
        $this->assertSame(['00000001'], array_column($data['off_plan_students'][0]['pending_courses'], 'course_code'));
        $this->assertSame(1, array_sum(array_column($data['advisor_breakdown'], 'follow_up')));

        $risk = $this->getData(self::URL.'/gpax/range_0_00_1_74?academic_year=2022&semester=1')['students'];
        $this->assertSame(['3001'], array_column($risk, 'student_code'));
    }

    public function test_the_advisor_trends_cover_every_year_with_results(): void
    {
        $this->student('3004', curriculumId: 4, attempts: [[2019, 1, 'A', 4]]);

        $years = array_column($this->getData(self::URL.'/history')['advisor_trends'], 'academic_year');

        $this->assertSame([2019, 2022, 2023], array_values(array_unique($years)));
    }

    public function test_history_uses_only_the_grades_up_to_the_selected_term(): void
    {
        $this->student('3004', curriculumId: 4, attempts: [[2022, 1, 'F', 0], [2022, 2, 'A', 4]]);

        $history = $this->getData(self::URL.'/history?calendar=thai&academic_year=2022&semester=1');

        $this->assertSame(['2565 ภาคต้น'], array_column($history['academic_terms'], 'term_label'));
        $this->assertSame([2022], array_column($history['advisor_trends'], 'academic_year'));
        $this->assertSame([1], array_column($history['advisor_trends'], 'semester_order'));
        $students = collect($history['gpa_by_study_year'][0]['cohorts'][0]['students'])->keyBy('student_code');
        $this->assertEquals(0, $students['3004']['gpa']);

        $full = $this->getData(self::URL.'/history?calendar=thai');
        $students = collect($full['gpa_by_study_year'][0]['cohorts'][0]['students'])->keyBy('student_code');
        $this->assertEquals(2, $students['3004']['gpa']);
    }

    public function test_combined_filters_apply_to_the_overview_history_and_student_lists(): void
    {
        $this->student('3004', curriculumId: 4, attempts: [[2022, 1, 'A', 4]], teacherId: 'fengtwo');
        $this->student('3005', curriculumId: 8, attempts: [[2022, 1, 'A', 4]]);
        $this->student('3006', curriculumId: 4, attempts: []);

        $query = '?calendar=thai&curriculum_id=4&teacher_id=fengone&academic_year=2022&semester=1';
        $overview = $this->getData(self::URL.$query);
        $roster = collect($overview['by_entry_year'])->flatMap(fn (array $year) => $year['students']);
        $this->assertSame(2, $overview['totals']['studying']);
        $this->assertEqualsCanonicalizing(['3001', '3002'], $roster->pluck('student_code')->all());
        $this->assertEqualsCanonicalizing(['3001'], array_column($overview['off_plan_students'], 'student_code'));

        $history = $this->getData(self::URL.'/history'.$query);
        $this->assertSame(['2565 ภาคต้น'], array_column($history['academic_terms'], 'term_label'));
        $this->assertSame(1, $history['academic_terms'][0]['no_result_count']);
        $annualStudents = collect($history['gpa_by_study_year'][0]['cohorts'][0]['students']);
        $this->assertEqualsCanonicalizing(['3001', '3002'], $annualStudents->pluck('student_code')->all());

        $term = $this->getData(self::URL.'/history/2022/1'.$query)['students'];
        $this->assertEqualsCanonicalizing(['3001', '3002'], array_column($term, 'student_code'));
        $missing = $this->getData(self::URL.'/history/2022/1/missing'.$query)['students'];
        $this->assertSame(['3006'], array_column($missing, 'student_code'));
        $risk = $this->getData(self::URL.'/gpax/range_0_00_1_74'.$query)['students'];
        $this->assertSame(['3001'], array_column($risk, 'student_code'));
    }

    public function test_a_term_needs_both_its_year_and_semester(): void
    {
        $this->getJson(self::URL.'?academic_year=2022', $this->headers())->assertUnprocessable();
        $this->getJson(self::URL.'?calendar=other', $this->headers())->assertUnprocessable();
    }

    public function test_options_need_the_department_head(): void
    {
        $this->getJson(self::URL.'/options', $this->headers(['teacher']))->assertForbidden();
    }

    /** @param list<array{int, int, string, int}> $attempts academic year, semester, grade and point */
    private function student(string $code, int $curriculumId, array $attempts, int $statusId = 1, string $teacherId = 'fengone'): void
    {
        $this->ids[$code] = $this->insertStudent([
            'student_code' => $code, 'teacher_id' => $teacherId, 'teacher_full_name' => 'อาจารย์หนึ่ง',
            'student_status_id' => $statusId, 'entry_year' => 2022, 'study_year' => 4,
            'gpax' => 3.00, 'study_plan_id' => 3, 'curriculum_id' => $curriculumId,
        ]);
        Storage::disk('local')->put('data/grade_attempts/'.$this->ids[$code].'.json', json_encode(['grade_attempts' => array_map(
            fn (array $attempt): array => [
                'academic_year' => $attempt[0], 'semester_order' => $attempt[1], 'study_year' => 1,
                'course_code' => '00000001', 'enrollment_type' => 'credit', 'credit' => 3,
                'grade_letter' => $attempt[2], 'grade_point' => $attempt[3],
            ],
            $attempts,
        )]));
    }

    private function getData(string $url): array
    {
        return $this->getJson($url, $this->headers())->assertOk()->json('data');
    }

    private function headers(array $roles = ['teacher', 'department_head']): array
    {
        return ['Authorization' => 'Bearer '.app(JwtIssuer::class)->issue([
            'role' => $roles, 'current_role' => 'teacher', 'name' => 'Tester', 'nontri_id' => 'fengone',
            'department_id' => 1, 'iat' => time(), 'exp' => time() + 3600,
        ])];
    }
}
