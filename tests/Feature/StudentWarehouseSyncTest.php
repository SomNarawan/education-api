<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class StudentWarehouseSyncTest extends TestCase
{
    public function test_it_copies_education_students_into_the_warehouse_and_leaves_other_students_alone(): void
    {
        $this->prepare();

        $this->artisan('warehouse:sync')->assertSuccessful();
        $dw = DB::connection('advisor_dw_sync');

        // A student of the warehouse keeps its key and curriculum; a new one gets both from the mapping.
        $this->assertSame(1, (int) $dw->table('dim_student')->where('student_code', '6600000001')->value('student_key'));
        $newKey = (int) $dw->table('dim_student')->where('student_code', '6700000002')->value('student_key');
        $this->assertSame(4, $newKey);
        $this->assertSame(2, (int) $dw->table('fact_student_admissions')->where('student_key', 1)->value('curriculum_key'));
        $this->assertSame(2, (int) $dw->table('fact_student_admissions')->where('student_key', $newKey)->value('curriculum_key'));

        // Education replaces the attempts of its own students; the other student keeps hers.
        $this->assertSame(2, $dw->table('fact_student_course')->where('student_key', 1)->count());
        $this->assertSame(0, $dw->table('fact_student_course')->where('student_key', 1)->where('subject_key', 99)->count());
        $this->assertSame(1, $dw->table('fact_student_course')->where('student_key', 3)->count());

        // The retake of 02204171 makes the first attempt stale.
        $attempts = $dw->table('fact_student_course as c')->join('dim_subject as s', 's.subject_key', '=', 'c.subject_key')
            ->where('c.student_key', 1)->where('s.subject_code', '02204171')->orderBy('c.attempt_no')->get(['c.attempt_no', 'c.is_latest_attempt']);
        $this->assertSame([[1, 0], [2, 1]], $attempts->map(fn ($row) => [(int) $row->attempt_no, (int) $row->is_latest_attempt])->all());

        // A new term and a new advisor are created once, and the subject the warehouse did not know is added.
        $this->assertSame(1, $dw->table('dim_academic_term')->where('academic_year', 2567)->where('semester', 1)->count());
        $this->assertSame(1, $dw->table('dim_advisor')->where('advisor_code', 'advisor-one')->count());
        $this->assertSame(1, $dw->table('dim_subject')->where('subject_code', '01999111')->count());

        // One snapshot per student and term, ended by the registry status of the student.
        $snapshots = $dw->table('fact_student_term_snapshot')->where('student_key', 1)->orderBy('term_key')->get();
        $this->assertCount(2, $snapshots);
        $this->assertSame('graduated', $snapshots->last()->registry_status);
        $this->assertSame(1, (int) $snapshots->last()->is_graduated);
        $this->assertSame('enrolled', $snapshots->first()->registry_status);
        $this->assertSame(3, $dw->table('fact_student_term_snapshot')->where('student_key', 3)->count());

        // The plan row of the retaken course is passed, with both attempts counted.
        $plan = $dw->table('fact_student_plan')->where('student_key', 1)->get();
        $this->assertCount(1, $plan);
        $this->assertSame(['02204171', 'passed', 2], [$plan[0]->subject_code, $plan[0]->plan_course_status, (int) $plan[0]->attempt_count]);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->prepare();
        $this->artisan('warehouse:sync')->assertSuccessful();
        $first = $this->counts();

        $this->artisan('warehouse:sync')->assertSuccessful();

        $this->assertSame($first, $this->counts());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->prepare();
        $before = $this->counts();

        $this->artisan('warehouse:sync', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame($before, $this->counts());
    }

    public function test_a_new_student_gets_the_curriculum_of_the_same_department_and_year(): void
    {
        $this->prepare();

        $this->artisan('warehouse:sync')->assertSuccessful();

        $key = (int) DB::connection('advisor_dw_sync')->table('dim_student')->where('student_code', '6700000002')->value('student_key');
        $this->assertSame(2, (int) DB::connection('advisor_dw_sync')->table('fact_student_admissions')->where('student_key', $key)->value('curriculum_key'));
    }

    public function test_a_student_whose_curriculum_cmis_does_not_know_is_skipped_and_named(): void
    {
        $this->prepare(cmisKnows: false);

        $this->artisan('warehouse:sync')
            ->expectsOutputToContain('skipped_no_curriculum')
            ->expectsOutputToContain('CURR-X')
            ->assertSuccessful();

        $this->assertSame(0, DB::connection('advisor_dw_sync')->table('dim_student')->where('student_code', '6700000002')->count());
        $this->assertSame(2, DB::connection('advisor_dw_sync')->table('fact_student_course')->where('student_key', 1)->count());
    }

    public function test_a_curriculum_the_warehouse_lacks_is_created_in_its_department(): void
    {
        $this->prepare(revisionYear: 2030);
        $dw = DB::connection('advisor_dw_sync');

        $this->artisan('warehouse:sync')->assertSuccessful();

        $curriculum = $dw->table('dim_curriculum')->where('curriculum_code', 'E29-2573')->first();
        $this->assertNotNull($curriculum);
        $this->assertSame(2, (int) $curriculum->department_key);
        $this->assertSame(2573, (int) $curriculum->curriculum_year);
        $this->assertSame(73, (int) $curriculum->curriculum_year_short);
        $this->assertSame('หลักสูตรวิศวกรรมศาสตรบัณฑิต สาขาวิชาคอมพิวเตอร์', $curriculum->curriculum_name_th);
        $this->assertSame(4, (int) $curriculum->duration_years);
        $this->assertSame(134, (int) $curriculum->total_credits);
        $key = (int) $dw->table('dim_student')->where('student_code', '6700000002')->value('student_key');
        $this->assertSame((int) $curriculum->curriculum_key, (int) $dw->table('fact_student_admissions')->where('student_key', $key)->value('curriculum_key'));

        $first = $this->counts();
        $this->artisan('warehouse:sync')->assertSuccessful();
        $this->assertSame($first, $this->counts());
    }

    public function test_a_department_the_warehouse_lacks_is_created_with_its_curriculum(): void
    {
        $this->prepare(department: 'Physics');
        $dw = DB::connection('advisor_dw_sync');

        $this->artisan('warehouse:sync')->assertSuccessful();

        $department = $dw->table('dim_department')->where('department_name_th', 'Physics')->first();
        $this->assertNotNull($department);
        $this->assertSame('D103', $department->department_code);
        $this->assertSame('วิทยาศาสตร์ กำแพงแสน', $department->faculty_name);
        $this->assertSame(1, $dw->table('dim_curriculum')->where('department_key', $department->department_key)->where('curriculum_code', 'D103-2565')->count());
        $this->assertSame(1, $dw->table('dim_student')->where('student_code', '6700000002')->count());
    }

    public function test_a_dry_run_creates_no_reference_rows(): void
    {
        $this->prepare(revisionYear: 2030, department: 'Physics');
        $before = $this->counts();

        $this->artisan('warehouse:sync', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame($before, $this->counts());
    }

    public function test_the_grade_scale_is_filled_in_when_the_warehouse_has_none(): void
    {
        $this->prepare();
        $dw = DB::connection('advisor_dw_sync');
        $dw->table('dim_grade')->delete();

        $this->artisan('warehouse:sync')->assertSuccessful();

        $this->assertSame(17, $dw->table('dim_grade')->count());
        $a = $dw->table('dim_grade')->where('grade_letter', 'A')->first();
        $this->assertSame(4.0, (float) $a->grade_point);
        $this->assertSame(1, (int) $a->is_pass);
        $this->assertSame(1, (int) $dw->table('dim_grade')->where('grade_letter', 'W')->value('is_withdrawn'));
        $key = (int) $dw->table('dim_student')->where('student_code', '6700000002')->value('student_key');
        $this->assertSame((int) $a->grade_key, (int) $dw->table('fact_student_course')->where('student_key', $key)->value('grade_key'));
    }

    public function test_a_listed_curriculum_code_overrides_the_automatic_match(): void
    {
        $this->prepare(revisionYear: 2030);
        config(['advisor_warehouse.curriculum_codes' => ['CURR-X' => 'E29-2565']]);

        $this->artisan('warehouse:sync')->assertSuccessful();

        $this->assertSame(1, DB::connection('advisor_dw_sync')->table('dim_student')->where('student_code', '6700000002')->count());
    }

    public function test_it_stops_without_writing_when_cmis_cannot_be_asked(): void
    {
        $this->prepare(cmisDown: true);
        $before = $this->counts();

        $this->artisan('warehouse:sync')->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_refuses_to_run_without_a_configured_warehouse(): void
    {
        $this->prepare();
        config(['database.connections.advisor_dw_sync.host' => '']);

        $this->artisan('warehouse:sync')->assertFailed();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $dw = DB::connection('advisor_dw_sync');

        return collect(['dim_grade', 'dim_department', 'dim_curriculum', 'dim_student', 'dim_advisor', 'dim_academic_term', 'dim_subject', 'fact_student_admissions', 'fact_student_course', 'fact_student_term_snapshot', 'fact_student_plan'])
            ->mapWithKeys(fn (string $table): array => [$table => $dw->table($table)->count()])
            ->all();
    }

    private function prepare(int $revisionYear = 2022, bool $cmisDown = false, string $department = 'Computer', bool $cmisKnows = true): void
    {
        Storage::fake('local');
        $cmis = $this->mock(CmisApi::class);
        $cmisDown
            ? $cmis->shouldReceive('getCurriculums')->andThrow(new RuntimeException('CMIS is down'))
            : $cmis->shouldReceive('getCurriculums')->andReturn($cmisKnows ? [
                ['id' => 4, 'code' => 'CURR-X', 'name_th' => 'หลักสูตรวิศวกรรมศาสตรบัณฑิต สาขาวิชาคอมพิวเตอร์ (หลักสูตรปรับปรุง พ.ศ. '.($revisionYear + 543).')',
                    'department_id' => 103, 'department_name_th' => $department, 'faculty_name_th' => $department === 'Physics' ? 'คณะวิทยาศาสตร์ กำแพงแสน' : 'คณะวิศวกรรมศาสตร์ กำแพงแสน',
                    'revision_year' => $revisionYear, 'duration_years' => 4, 'total_credits_min' => 134, 'level' => 'bachelor'],
            ] : []);
        Schema::create('student_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('status_name');
        });
        Schema::create('students', function (Blueprint $table): void {
            $table->id();
            $table->string('student_code');
            $table->string('first_name_th')->nullable();
            $table->string('last_name_th')->nullable();
            $table->string('teacher_id')->nullable();
            $table->string('teacher_full_name')->nullable();
            $table->integer('student_status_id');
            $table->string('curriculum_code')->nullable();
            $table->integer('curriculum_id')->nullable();
            $table->integer('study_plan_id')->nullable();
            $table->integer('entry_year')->nullable();
            $table->integer('study_year')->nullable();
            $table->integer('study_semester')->nullable();
            $table->softDeletes();
        });
        DB::table('student_statuses')->insert([
            ['id' => 1, 'status_name' => Status::STUDYING],
            ['id' => 2, 'status_name' => 'จบการศึกษา'],
        ]);
        DB::table('students')->insert([
            // In the warehouse already; graduated; failed 02204171 once and passed it later.
            ['id' => 1, 'student_code' => '6600000001', 'first_name_th' => 'A', 'last_name_th' => 'One', 'teacher_id' => 'advisor-one', 'teacher_full_name' => 'Advisor One',
                'student_status_id' => 2, 'curriculum_code' => 'CURR-X', 'curriculum_id' => 4, 'study_plan_id' => 7, 'entry_year' => 2023, 'study_year' => 1, 'study_semester' => 2],
            // Not in the warehouse yet.
            ['id' => 2, 'student_code' => '6700000002', 'first_name_th' => 'B', 'last_name_th' => 'Two', 'teacher_id' => 'advisor-one', 'teacher_full_name' => 'Advisor One',
                'student_status_id' => 1, 'curriculum_code' => 'CURR-X', 'curriculum_id' => 4, 'study_plan_id' => 7, 'entry_year' => 2024, 'study_year' => 1, 'study_semester' => 1],
            // Education has no grades of this student: the warehouse rows stay as they are.
            ['id' => 3, 'student_code' => '6600000003', 'first_name_th' => 'C', 'last_name_th' => 'Three', 'teacher_id' => 'advisor-one', 'teacher_full_name' => 'Advisor One',
                'student_status_id' => 1, 'curriculum_code' => 'CURR-X', 'curriculum_id' => 4, 'study_plan_id' => 7, 'entry_year' => 2023, 'study_year' => 2, 'study_semester' => 1],
        ]);
        $this->grades(1, [
            ['course_code' => '02204171', 'academic_year' => 2023, 'semester_order' => 1, 'grade_letter' => 'F', 'credit' => 3],
            ['course_code' => '02204171', 'academic_year' => 2023, 'semester_order' => 2, 'grade_letter' => 'B', 'credit' => 3],
        ]);
        $this->grades(2, [
            ['course_code' => '01999111', 'academic_year' => 2024, 'semester_order' => 1, 'grade_letter' => 'A', 'credit' => 3, 'course_name' => 'New course'],
        ]);
        Storage::disk('local')->put('data/study_plan/6600000001.json', json_encode(['data' => [
            ['course_code' => '02204171', 'course_name' => 'Programming', 'credit' => 3, 'plan_study_year' => 1, 'plan_semester_order' => 1],
        ]], JSON_THROW_ON_ERROR));

        config([
            'advisor_warehouse.curriculum_codes' => [],
            'database.connections.advisor_dw_sync' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'host' => 'configured-for-test'],
        ]);
        DB::connection('advisor_dw_sync')->unprepared("
            CREATE TABLE dim_department (department_key INTEGER PRIMARY KEY, department_code TEXT, department_name_th TEXT, department_initials_th TEXT, faculty_name TEXT);
            INSERT INTO dim_department VALUES (1, 'E06', 'Civil', NULL, NULL), (2, 'E29', 'Computer', 'วศ.คอม', 'วิศวกรรมศาสตร์ กำแพงแสน');
            CREATE TABLE dim_curriculum (curriculum_key INTEGER PRIMARY KEY, curriculum_code TEXT, curriculum_name_th TEXT, curriculum_short_name TEXT, curriculum_year INT, curriculum_year_short INT, duration_years INT, total_credits INT, department_key INT);
            INSERT INTO dim_curriculum VALUES (1, 'E06-2560', 'Civil 60', 'Civil 60', 2560, 60, 4, 150, 1), (2, 'E29-2565', 'Computer 65', 'วศ.คอม 65', 2565, 65, 4, 134, 2);
            CREATE TABLE dim_grade (grade_key INTEGER PRIMARY KEY, grade_letter TEXT, grade_point REAL, is_pass INT, counts_in_gpa INT, is_withdrawn INT);
            INSERT INTO dim_grade VALUES (1, 'A', 4, 1, 1, 0), (2, 'B+', 3.5, 1, 1, 0), (3, 'B', 3, 1, 1, 0), (4, 'C+', 2.5, 1, 1, 0), (5, 'C', 2, 1, 1, 0), (6, 'D+', 1.5, 1, 1, 0), (7, 'D', 1, 1, 1, 0), (8, 'F', 0, 0, 1, 0), (9, 'W', NULL, 0, 0, 1), (10, 'P', NULL, 1, 0, 0), (11, 'S', NULL, 1, 0, 0);
            CREATE TABLE dim_student (student_key INTEGER PRIMARY KEY, student_code TEXT, first_name TEXT, last_name TEXT, gender TEXT, cohort_year INT, admission_year INT, education_level TEXT);
            INSERT INTO dim_student VALUES (1, '6600000001', 'Old', 'Name', 'F', 66, 2566, 'ปริญญาตรี'), (3, '6600000003', 'C', 'Three', 'M', 66, 2566, 'ปริญญาตรี');
            CREATE TABLE dim_advisor (advisor_key INTEGER PRIMARY KEY, advisor_code TEXT, academic_title TEXT, full_name_th TEXT, department_key INT);
            CREATE TABLE dim_academic_term (term_key INTEGER PRIMARY KEY, academic_year INT, semester INT, semester_name TEXT, term_label TEXT, term_order INT);
            INSERT INTO dim_academic_term VALUES (1, 2566, 1, 'ภาคต้น', '1/2566', 25661), (2, 2566, 2, 'ภาคปลาย', '2/2566', 25662);
            CREATE TABLE dim_subject (subject_key INTEGER PRIMARY KEY, subject_code TEXT, subject_course_year INT, is_latest_version INT, subject_name_th TEXT, subject_name_en TEXT, credit INT, subject_type TEXT, subject_group TEXT, subject_category TEXT);
            INSERT INTO dim_subject VALUES (10, '02204171', 65, 1, 'Programming', 'Programming', 3, NULL, NULL, NULL), (99, '02204999', 65, 1, 'Old', 'Old', 3, NULL, NULL, NULL);
            CREATE TABLE fact_student_admissions (curriculum_key INT, cohort_year INT, student_key INT, admission_term_key INT, department_key INT, tcas_key INT, school_key INT, initial_advisor_key INT, intake_count INT, high_school_gpa REAL);
            INSERT INTO fact_student_admissions VALUES (2, 66, 1, 1, 2, NULL, NULL, NULL, 1, NULL), (2, 66, 3, 1, 2, NULL, NULL, NULL, 1, NULL);
            CREATE TABLE fact_student_course (curriculum_key INT, student_key INT, subject_key INT, term_key INT, cohort_year INT, grade_key INT, credit_registered INT, grade_point REAL, attempt_no INT, is_latest_attempt INT);
            INSERT INTO fact_student_course VALUES (2, 1, 99, 1, 66, 1, 3, 4.0, 1, 1), (2, 3, 10, 1, 66, 1, 3, 4.0, 1, 1);
            CREATE TABLE fact_student_term_snapshot (student_key INT, term_key INT, curriculum_key INT, department_key INT, cohort_year INT, advisor_key INT, tcas_key INT, study_year_level INT, study_term INT, registry_status TEXT, plan_status TEXT, grade_tier TEXT, term_gpa REAL, gpax_cumulative REAL, term_credits INT, cumulative_credits INT, is_enrolled INT, is_graduated INT, is_terminated INT, is_resigned INT, is_on_plan INT, is_off_plan INT, is_remaining INT, is_at_risk INT);
            INSERT INTO fact_student_term_snapshot VALUES
              (3, 1, 2, 2, 66, NULL, NULL, 1, 1, 'enrolled', 'on_plan', 'normal', 4.0, 4.0, 3, 3, 1, 0, 0, 0, 1, 0, 0, 0),
              (3, 2, 2, 2, 66, NULL, NULL, 1, 2, 'enrolled', 'on_plan', 'normal', 4.0, 4.0, 3, 6, 1, 0, 0, 0, 1, 0, 0, 0),
              (3, 2, 2, 2, 66, NULL, NULL, 2, 1, 'enrolled', 'on_plan', 'normal', 4.0, 4.0, 3, 9, 1, 0, 0, 0, 1, 0, 0, 0);
            CREATE TABLE fact_student_plan (curriculum_key INT, student_key INT, subject_code TEXT, planned_term_key INT, planned_year INT, planned_semester INT, cohort_year INT, latest_grade_key INT, credit_registered INT, weighted_grade_point REAL, attempt_count INT, plan_course_status TEXT, is_on_plan INT);
        ");
    }

    private function grades(int $studentId, array $attempts): void
    {
        Storage::disk('local')->put(StudentDataPaths::gradeAttempts($studentId), json_encode(['grade_attempts' => $attempts], JSON_THROW_ON_ERROR));
    }
}
