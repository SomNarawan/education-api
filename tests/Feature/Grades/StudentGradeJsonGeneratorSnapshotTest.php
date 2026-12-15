<?php

namespace Tests\Feature\Grades;

use App\Services\Grades\StudentGradeJsonGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pins every file and student summary the generator writes for a realistic
 * run (study plan 3 of computer engineering): two imports that merge and
 * overwrite attempts, failures and retakes, electives that fill and overflow
 * their groups, audit enrolments, a recalculation, a semester reset, a fresh
 * student and a full reset.
 *
 * The snapshot was recorded from the generator before it was split into
 * smaller classes. To record it again on purpose, run the test with
 * UPDATE_GRADE_SNAPSHOT=1 and review the diff of the JSON file.
 */
class StudentGradeJsonGeneratorSnapshotTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/grade_generator';

    private const STUDENT = '6520500001';

    private const NEW_STUDENT = '6620500002';

    // The rows below are inserted in this order, so they get these ids.
    private const STUDENT_ID = 1;

    private const NEW_STUDENT_ID = 2;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // A trimmed students table rather than the migrations: the snapshot
        // records this table's rows as they were before the generator split.
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->string('student_code');
            $table->integer('entry_year')->nullable();
            $table->integer('study_year')->nullable();
            $table->integer('study_semester')->nullable();
            $table->decimal('gpa', 3, 2)->nullable();
            $table->decimal('gpax', 3, 2)->nullable();
            $table->integer('passed_credits')->nullable();
            $table->integer('not_passed_credits')->nullable();
            $table->integer('overed_credits')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $this->travelTo('2026-11-29 12:00:00');
        DB::table('students')->insert([
            ['student_code' => self::STUDENT, 'entry_year' => 2565, 'study_year' => 2, 'study_semester' => 1],
            ['student_code' => self::NEW_STUDENT, 'entry_year' => 2566, 'study_year' => 1, 'study_semester' => 1],
        ]);
    }

    public function test_generated_files_match_the_recorded_snapshot(): void
    {
        $generator = app(StudentGradeJsonGenerator::class);
        $plan = json_decode(file_get_contents(self::FIXTURES.'/study_plan_3_courses.json'), true);
        $steps = [];

        $generator->generate(self::STUDENT_ID, $this->firstYearAttempts(), $plan, 3, 11);
        $steps['generate_first_import'] = $this->state();

        $generator->generate(self::STUDENT_ID, $this->secondYearAttempts(), $plan, 3, 12);
        $steps['generate_second_import'] = $this->state();

        $this->assertTrue($generator->recalculate(self::STUDENT_ID, $plan, 3));
        $steps['recalculate'] = $this->state();

        $steps['reset_year_1_semester_2_count'] = $generator->resetSemester(self::STUDENT_ID, 1, 2, $plan, 3);
        $steps['reset_year_1_semester_2'] = $this->state();

        $steps['reset_missing_semester_count'] = $generator->resetSemester(self::STUDENT_ID, 4, 2, $plan, 3);

        $generator->initializeEnrollments(self::NEW_STUDENT_ID, $plan, 3);
        $steps['initialize_new_student'] = $this->state();

        $this->assertFalse($generator->recalculate(self::NEW_STUDENT_ID, $plan, 3));

        $steps['reset_all_count'] = $generator->resetAll(self::STUDENT_ID);
        $steps['reset_all'] = $this->state();

        $this->assertNull($generator->resetAll(self::STUDENT_ID));

        $snapshotPath = self::FIXTURES.'/snapshot.json';
        $actual = json_encode($steps, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        if (getenv('UPDATE_GRADE_SNAPSHOT') === '1' || ! is_file($snapshotPath)) {
            file_put_contents($snapshotPath, $actual);
            $this->markTestIncomplete('Snapshot recorded; run the test again to compare.');
        }

        $this->assertSame(file_get_contents($snapshotPath), $actual);
    }

    public function test_group_graphs_of_groups_no_longer_in_the_plan_are_removed(): void
    {
        $generator = app(StudentGradeJsonGenerator::class);
        $plan = json_decode(file_get_contents(self::FIXTURES.'/study_plan_3_courses.json'), true);
        $disk = Storage::disk('local');
        $directory = 'data/graph/by_group';

        $generator->generate(self::STUDENT_ID, $this->firstYearAttempts(), $plan, 3, 11);
        $groupCount = count($disk->files($directory));
        // Left from a plan with more groups, and another student's file.
        $disk->put("{$directory}/1_".($groupCount + 1).'.json', '[]');
        $disk->put("{$directory}/1_".($groupCount + 2).'.json', '[]');
        $disk->put("{$directory}/11_1.json", '[]');

        $this->assertTrue($generator->recalculate(self::STUDENT_ID, $plan, 3));

        $this->assertCount($groupCount + 1, $disk->files($directory));
        $disk->assertMissing("{$directory}/1_".($groupCount + 1).'.json');
        $disk->assertExists("{$directory}/11_1.json");

        $generator->resetAll(self::STUDENT_ID);

        $this->assertSame(["{$directory}/11_1.json"], $disk->files($directory));
    }

    public function test_a_requirement_counted_in_hours_is_marked_as_hours(): void
    {
        $plan = json_decode(file_get_contents(self::FIXTURES.'/study_plan_3_courses.json'), true);
        // The stored categories of plan 3: training (node 2843) is 240 hours.
        Storage::disk('local')->put('data/study_plans/3/categories.json', json_encode(['data' => [
            ['id' => 2780, 'code' => 'SPEC', 'requirement_unit' => 'credits', 'children' => [
                ['id' => 2781, 'requirement_unit' => 'credits', 'children' => []],
            ]],
            ['id' => 2843, 'code' => 'TRAIN', 'requirement_unit' => 'hours', 'children' => []],
        ]]));

        app(StudentGradeJsonGenerator::class)->generate(self::STUDENT_ID, $this->firstYearAttempts(), $plan, 3, 11);

        $units = [];
        foreach (json_decode(Storage::disk('local')->get('data/enrollments/1.json'), true) as $record) {
            $units[$record['course_name']] = $record['credit_unit'];
        }
        $this->assertSame('hours', $units['หมวดการฝึกงาน']);
        $this->assertSame(['credits'], array_values(array_unique(array_diff_key($units, ['หมวดการฝึกงาน' => true]))));
    }

    /**
     * @return array{files: array<string, mixed>, students: list<array<string, mixed>>}
     */
    private function state(): array
    {
        $disk = Storage::disk('local');
        $files = [];

        foreach (collect($disk->allFiles('data'))->sort()->values() as $path) {
            $files[$path] = json_decode($disk->get($path), true);
        }

        return [
            'files' => $files,
            'students' => DB::table('students')->orderBy('id')->get()
                ->map(fn ($row) => (array) $row)->all(),
        ];
    }

    private function attempt(
        string $course,
        int $year,
        int $semester,
        string $grade,
        ?float $point,
        string $type = 'credit',
    ): array {
        return [
            'student_code' => self::STUDENT,
            'course_code' => $course,
            'academic_year' => $year,
            'semester_order' => $semester,
            'semester' => [1 => 'ภาคต้น', 2 => 'ภาคปลาย', 3 => 'ภาคฤดูร้อน'][$semester],
            'enrollment_type' => $type,
            'grade_letter' => $grade,
            'grade_point' => $point,
        ];
    }

    private function firstYearAttempts(): array
    {
        return [
            // Year 1, first semester: fixed courses, one failure, group electives.
            $this->attempt('01417167', 2022, 1, 'A', 4),
            $this->attempt('01420111', 2022, 1, 'B+', 3.5),
            $this->attempt('01420113', 2022, 1, 'B', 3),
            $this->attempt('01999111', 2022, 1, 'C+', 2.5),
            $this->attempt('02204171', 2022, 1, 'F', 0),
            $this->attempt('01175111', 2022, 1, 'S', null, 'credit'),
            $this->attempt('01355101', 2022, 1, 'B', 3),
            $this->attempt('01361101', 2022, 1, 'C', 2),
            // An audited course does not count towards credits or GPA.
            $this->attempt('01175112', 2022, 1, 'S', null, 'audit'),

            // Year 1, second semester: retake, withdrawal, overflowing group.
            $this->attempt('02204171', 2022, 2, 'B', 3),
            $this->attempt('01417168', 2022, 2, 'D+', 1.5),
            $this->attempt('01420112', 2022, 2, 'W', null),
            $this->attempt('01420114', 2022, 2, 'A', 4),
            $this->attempt('02204111', 2022, 2, 'D', 1),
            $this->attempt('02204121', 2022, 2, 'F', 0),
            $this->attempt('02204172', 2022, 2, 'P', null),
            $this->attempt('01173151', 2022, 2, 'B+', 3.5),
            $this->attempt('01007101', 2022, 2, 'A', 4),
            $this->attempt('01355102', 2022, 2, 'C', 2),
            $this->attempt('01355103', 2022, 2, 'B', 3),
            $this->attempt('01355104', 2022, 2, 'A', 4),
        ];
    }

    private function secondYearAttempts(): array
    {
        return [
            // Same key as an earlier attempt: the later import wins.
            $this->attempt('02204111', 2022, 2, 'C', 2),
            // Year 2, summer retake of a failed course.
            $this->attempt('02204121', 2023, 3, 'C+', 2.5),
            $this->attempt('01403114', 2023, 1, 'A', 4),
            $this->attempt('01403117', 2023, 1, 'B', 3),
            $this->attempt('01417267', 2023, 1, 'F', 0),
            $this->attempt('02204221', 2023, 1, 'B+', 3.5),
            $this->attempt('02204231', 2023, 1, 'A', 4),
            $this->attempt('02204271', 2023, 1, 'C+', 2.5),
            $this->attempt('01004101', 2023, 2, 'B', 3),
            $this->attempt('01005101', 2023, 2, 'C', 2),
            $this->attempt('02204421', 2023, 2, 'A', 4),
            $this->attempt('02738342', 2023, 2, 'B+', 3.5),
            $this->attempt('01418101', 2023, 2, 'U', null),
        ];
    }
}
