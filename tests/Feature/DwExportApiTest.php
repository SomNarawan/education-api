<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\External\CmisRequestException;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class DwExportApiTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const BASE = '/api/dw/v1';

    private const API_KEY = 'test-dw-api-key';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'dw_api.api_key' => self::API_KEY,
            'filesystems.json_data_disk' => 'local',
        ]);

        $this->seedMasterData();
        $this->seedGeoAndSchool();
        $this->seedSyncAndImportTypes();
        $this->insertDepartment(1, 1, ['th_name' => 'ภาควิชาวิศวกรรมคอมพิวเตอร์', 'en_short_name' => 'CPE']);
        $this->insertDepartment(2, 1, ['th_name' => 'ภาควิชาวิศวกรรมโยธา', 'en_short_name' => 'CE', 'status' => 'inactive']);
    }

    public function test_missing_or_wrong_or_unconfigured_api_key_returns_401(): void
    {
        $this->getJson(self::BASE.'/sync-metadata')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('errors.auth.dw_api_key_invalid'));

        $this->withHeader('X-API-KEY', 'wrong-key')
            ->getJson(self::BASE.'/sync-metadata')
            ->assertUnauthorized()
            ->assertJsonPath('message', __('errors.auth.dw_api_key_invalid'));

        config(['dw_api.api_key' => null]);

        $this->withHeader('X-API-KEY', self::API_KEY)
            ->getJson(self::BASE.'/sync-metadata')
            ->assertUnauthorized()
            ->assertJsonPath('message', __('errors.auth.dw_api_key_invalid'));
    }

    public function test_validation_errors_return_thai_messages(): void
    {
        $dateResponse = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/students?updated_since=not-a-date')
            ->assertUnprocessable();

        $this->assertStringContainsString(
            'เวลาที่อัปเดตตั้งแต่',
            (string) $dateResponse->json('message'),
        );

        $cmisResponse = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/curriculums?include_cmis=invalid')
            ->assertUnprocessable();

        $this->assertStringContainsString(
            'รวมข้อมูลจาก CMIS',
            (string) $cmisResponse->json('message'),
        );
    }

    public function test_sync_metadata_and_reference_dimensions_export_raw_data(): void
    {
        $this->insertStudent([
            'student_code' => '6520500001',
            'teacher_id' => 'fengtest',
            'teacher_full_name' => 'ผศ.ดร. ทดสอบ ระบบ',
            'high_school_id' => 10,
        ]);
        $this->insertStudent([
            'student_code' => '6520500002',
            'deleted_at' => now(),
        ]);

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/sync-metadata')
            ->assertOk()
            ->assertJsonPath('data.students.total_active', 1)
            ->assertJsonPath('data.students.total_deleted', 1);

        $departments = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/departments')
            ->assertOk()
            ->json('data.items');

        $this->assertCount(2, $departments);
        $this->assertSame('inactive', $departments[1]['status']);

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/schools')
            ->assertOk()
            ->assertJsonPath('data.items.0.school_name', 'โรงเรียนทดสอบ')
            ->assertJsonPath('data.items.0.province_name', 'นครปฐม');

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/admission-channels')
            ->assertOk()
            ->assertJsonCount(4, 'data.items');

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/advisors')
            ->assertOk()
            ->assertJsonPath('data.items.0.teacher_id', 'fengtest')
            ->assertJsonPath('data.items.0.student_count', 1);

        $grades = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/grades')
            ->assertOk()
            ->assertJsonPath('data.items.0.grade_letter', 'NONE')
            ->assertJsonPath('data.items.1.grade_letter', 'A')
            ->json('data.items');

        $gradesByKey = collect($grades)->keyBy('grade_key');
        $this->assertSame('F', $gradesByKey[8]['grade_letter']);
        $this->assertSame('W', $gradesByKey[9]['grade_letter']);
        $this->assertSame('I', $gradesByKey[14]['grade_letter']);
        $this->assertSame('?', $gradesByKey[99]['grade_letter']);
    }

    public function test_curriculums_merges_cmis_when_available(): void
    {
        $this->insertStudent(['student_code' => '6520500010', 'curriculum_id' => 4, 'study_plan_id' => 3]);
        $this->seedStudyPlan(3, 138);

        $this->mock(CmisApi::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getCurriculums')->once()->andReturn([
                [
                    'id' => 4,
                    'code' => 'E29-2565',
                    'name_th' => 'วิศวกรรมคอมพิวเตอร์ (2565)',
                    'duration_years' => 4,
                    'total_credits_min' => 138,
                ],
            ]);
        });

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/curriculums')
            ->assertOk()
            ->assertJsonPath('data.meta.cmis_available', true)
            ->assertJsonPath('data.curriculums.0.curriculum_name_th', 'วิศวกรรมคอมพิวเตอร์ (2565)')
            ->assertJsonPath('data.study_plans.0.study_plan_id', 3);
    }

    public function test_curriculums_falls_back_gracefully_when_cmis_fails(): void
    {
        $this->insertStudent(['student_code' => '6520500010', 'curriculum_id' => 4, 'study_plan_id' => 3]);
        $this->seedStudyPlan(3, 138);

        $this->mock(CmisApi::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getCurriculums')->once()->andThrow(new CmisRequestException('CMIS down'));
        });

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/curriculums')
            ->assertOk()
            ->assertJsonPath('data.meta.cmis_available', false)
            ->assertJsonPath('data.curriculums.0.curriculum_code', 'CUR-4')
            ->assertJsonPath('data.curriculums.0.total_credits_min', 138);
    }

    public function test_subjects_and_academic_terms_read_study_plans_and_attempts(): void
    {
        $this->seedStudyPlan(3, 138);
        $studentId = $this->insertStudent([
            'student_code' => '6520500020',
            'entry_year' => 2022,
            'study_plan_id' => 3,
        ]);

        app(LocalJsonFileStore::class)->write(StudentDataPaths::gradeAttempts($studentId), [
            'source_import_id' => 7,
            'grade_attempts' => [
                [
                    'course_code' => '02204111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'F',
                    'grade_point' => 0.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
            ],
        ]);

        $subjects = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/subjects')
            ->assertOk()
            ->json('data.items');

        $byCode = collect($subjects)->keyBy('course_code');
        $this->assertTrue($byCode->has('02204111'));
        $this->assertTrue($byCode->has('02204399'));
        $this->assertSame('hours', $byCode['02204399']['credit_unit']);
        $this->assertFalse($byCode->has('01355XXX'));

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/academic-terms')
            ->assertOk()
            ->assertJsonPath('data.items.0.term_order', 25651)
            ->assertJsonPath('data.items.0.term_label', '1/2565');
    }

    public function test_students_supports_cursor_pagination_incremental_filter_and_soft_deletes(): void
    {
        $oldTime = now()->subDays(5);
        $recentTime = now()->subHour();

        $s1 = $this->insertStudent([
            'student_code' => '6520500101',
            'entry_year' => 2022,
            'updated_at' => $oldTime,
        ]);
        $s2 = $this->insertStudent([
            'student_code' => '6520500102',
            'entry_year' => 2023,
            'updated_at' => $recentTime,
        ]);
        $s3 = $this->insertStudent([
            'student_code' => '6520500103',
            'entry_year' => 2024,
            'updated_at' => $oldTime,
            'deleted_at' => $recentTime,
        ]);

        $page1 = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/students?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.meta.has_more', true)
            ->assertJsonPath('data.meta.next_cursor', $s2)
            ->json('data');

        $this->assertSame(65, $page1['items'][0]['cohort_year']);
        $this->assertSame(25651, $page1['items'][0]['admission_term_order']);

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE."/students?after_id={$s2}&per_page=2")
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $s3)
            ->assertJsonPath('data.meta.has_more', false);

        $since = urlencode(now()->subDay()->toIso8601String());

        $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE."/students?updated_since={$since}&include_deleted=1")
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $s2)
            ->assertJsonPath('data.items.1.id', $s3);
    }

    public function test_student_courses_snapshots_and_slot_based_plan_fulfillments(): void
    {
        $this->seedStudyPlan(3, 138);

        $s1 = $this->insertStudent([
            'student_code' => '6520500201',
            'entry_year' => 2022,
            'study_year' => 1,
            'study_semester' => 2,
            'study_plan_id' => 3,
            'gpa' => 3.50,
            'gpax' => 2.80,
            'passed_credits' => 6,
        ]);
        $s2NoGrades = $this->insertStudent([
            'student_code' => '6520500202',
            'entry_year' => 2023,
            'study_year' => 1,
            'study_semester' => 1,
            'study_plan_id' => 3,
            'gpa' => 0,
            'gpax' => 0,
            'passed_credits' => 0,
        ]);

        app(LocalJsonFileStore::class)->write(StudentDataPaths::gradeAttempts($s1), [
            'source_import_id' => 9,
            'grade_attempts' => [
                [
                    'course_code' => '02204111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'F',
                    'grade_point' => 0.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '02204111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคปลาย',
                    'semester_order' => 2,
                    'study_year' => 1,
                    'grade_letter' => 'B',
                    'grade_point' => 3.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '01355101',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'A',
                    'grade_point' => 4.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '02204399',
                    'academic_year' => 2022,
                    'semester' => 'ภาคปลาย',
                    'semester_order' => 2,
                    'study_year' => 1,
                    'grade_letter' => 'S',
                    'grade_point' => null,
                    'enrollment_type' => 'credit',
                    'credit' => 200,
                    '_is_in_plan' => true,
                ],
            ],
        ]);

        $planSlots = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/plan-slots')
            ->assertOk()
            ->json('data.items');

        $slotsByCode = collect($planSlots)->keyBy('slot_code');
        $this->assertSame('fixed', $slotsByCode['02204111']['slot_type']);
        $this->assertSame('elective', $slotsByCode['01355XXX']['slot_type']);
        $this->assertNull($slotsByCode['01355XXX']['subject_code']);
        $this->assertSame('hours', $slotsByCode['02204399']['slot_type']);
        $this->assertSame('02204399', $slotsByCode['02204399']['subject_code']);
        $this->assertSame('hours', $slotsByCode['TRAIN']['slot_type']);
        $this->assertNull($slotsByCode['TRAIN']['subject_code']);

        $courses = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-courses')
            ->assertOk()
            ->json('data.items');

        $this->assertCount(4, $courses);
        $this->assertSame(1, $courses[0]['attempt_no']);
        $this->assertFalse($courses[0]['is_latest_attempt']);
        $this->assertSame('fixed', $courses[0]['allocation_type']);
        $this->assertNotNull($courses[0]['plan_slot_key']);
        $this->assertSame('elective', $courses[1]['allocation_type']);
        $this->assertSame($slotsByCode['01355XXX']['source_slot_key'], $courses[1]['plan_slot_key']);
        $this->assertSame(2, $courses[2]['attempt_no']);
        $this->assertTrue($courses[2]['is_latest_attempt']);
        $this->assertSame('hours', $courses[3]['credit_unit']);
        $this->assertSame('hours', $courses[3]['allocation_type']);

        $snapshots = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-term-snapshots')
            ->assertOk()
            ->json('data.items');

        $this->assertCount(3, $snapshots);
        $this->assertSame(25651, $snapshots[0]['term_order']);
        $this->assertFalse($snapshots[0]['is_latest_term']);
        $this->assertSame('off_plan', $snapshots[0]['plan_status']);
        $this->assertSame(25652, $snapshots[1]['term_order']);
        $this->assertTrue($snapshots[1]['is_latest_term']);
        $this->assertSame('off_plan', $snapshots[1]['plan_status']);
        $this->assertSame(2.33, $snapshots[1]['gpax_cumulative']);
        // 02204399 (200 training hours) must not inflate term_credits or cumulative_credits.
        $this->assertSame(3, $snapshots[1]['term_credits']);
        $this->assertSame(6, $snapshots[1]['cumulative_credits']);
        $this->assertSame($s2NoGrades, $snapshots[2]['student_id']);
        $this->assertTrue($snapshots[2]['is_latest_term']);
        $this->assertSame('n_a', $snapshots[2]['plan_status']);
        $this->assertNull($snapshots[2]['gpax_cumulative']);
        $this->assertSame('unknown', $snapshots[2]['grade_tier']);
        $this->assertFalse($snapshots[2]['has_grade_history']);

        $fulfillments = $this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-plan-fulfillments')
            ->assertOk()
            ->json('data.items');

        // Student 1 (up to year 1 term 2):
        // - 02204111 (fixed, passed on 2nd try)
        // - 01355XXX (elective, passed with 01355101)
        // - 02204112 (fixed, not registered)
        // - 02204399 (hours, graded S -> included)
        // - TRAIN (hours, ungraded -> excluded)
        // - 02204211 (year 2 fixed -> excluded)
        $s1Rows = collect($fulfillments)->where('student_id', $s1)->keyBy('slot_code');
        $this->assertSame(['02204111', '01355XXX', '02204112', '02204399'], $s1Rows->keys()->values()->all());

        $this->assertSame('passed', $s1Rows['02204111']['plan_course_status']);
        $this->assertTrue($s1Rows['02204111']['is_on_plan']);
        $this->assertSame(2, $s1Rows['02204111']['attempt_count']);
        $this->assertSame(6, $s1Rows['02204111']['credit_registered']);
        $this->assertSame(1.5, $s1Rows['02204111']['weighted_grade_point']);
        $this->assertSame(25651, $s1Rows['02204111']['planned_term_order']);

        $this->assertSame('elective', $s1Rows['01355XXX']['slot_type']);
        $this->assertNull($s1Rows['01355XXX']['subject_code']);
        $this->assertSame('passed', $s1Rows['01355XXX']['plan_course_status']);
        $this->assertTrue($s1Rows['01355XXX']['is_on_plan']);
        $this->assertSame(3, $s1Rows['01355XXX']['completed_credit']);
        $this->assertSame(0, $s1Rows['01355XXX']['remaining_credit']);
        $this->assertSame(1, $s1Rows['01355XXX']['matched_course_count']);
        $this->assertSame('01355101', $s1Rows['01355XXX']['matched_course_codes']);

        $this->assertSame('not_registered', $s1Rows['02204112']['plan_course_status']);
        $this->assertFalse($s1Rows['02204112']['is_on_plan']);
        $this->assertSame('NONE', $s1Rows['02204112']['latest_grade_letter']);
        $this->assertSame(25652, $s1Rows['02204112']['planned_term_order']);

        $this->assertSame('hours', $s1Rows['02204399']['slot_type']);
        $this->assertSame('hours', $s1Rows['02204399']['credit_unit']);
        $this->assertSame('passed', $s1Rows['02204399']['plan_course_status']);
        $this->assertFalse($s1Rows->has('TRAIN'));
    }

    public function test_elective_partial_free_elective_missing_elective_off_plan_and_hours_exclusion(): void
    {
        $store = app(LocalJsonFileStore::class);
        $store->write('data/study_plans/7/categories.json', [
            'data' => [
                ['id' => 900, 'requirement_unit' => 'hours', 'children' => []],
            ],
        ]);
        $store->write('data/study_plans/7/courses.json', [
            [
                'curriculum_id' => 4,
                'curriculum_plan_id' => 7,
                'total_credits_min' => 15,
                'data' => [
                    [
                        'curriculum_plan_structure_term_item_id' => 101,
                        'course_code' => '02204111',
                        'course_name' => 'คณิตศาสตร์ดิสครีต',
                        'credit' => 3,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                    ],
                    [
                        'curriculum_plan_structure_term_item_id' => 102,
                        'course_code' => 'SPEC-ELECTIVE-POOL',
                        'course_name' => 'วิชาเลือกเฉพาะ',
                        'credit' => 6,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                        'courses' => [
                            ['course_code' => '02204421', 'course_name' => 'เลือก 1', 'credit' => 3],
                            ['course_code' => '02204422', 'course_name' => 'เลือก 2', 'credit' => 3],
                        ],
                    ],
                    [
                        'curriculum_plan_structure_term_item_id' => 103,
                        'course_code' => 'KPS-FREE-ELECTIVE-NONGE-2569',
                        'course_name' => 'วิชาเลือกเสรี',
                        'credit' => 3,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 2,
                        'plan_year_be' => 2565,
                        'course_category_code' => 'FREE',
                        'course_category' => 'หมวดวิชาเลือกเสรี',
                        'courses' => [
                            ['course_code' => '01999222', 'course_name' => 'เลือกเสรีในลิสต์', 'credit' => 3],
                        ],
                    ],
                    [
                        'curriculum_plan_structure_term_item_id' => 104,
                        'course_code' => 'TRAIN',
                        'course_name' => 'หมวดการฝึกงาน',
                        'credit' => 240,
                        'curriculum_structure_node_id' => 900,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2565,
                        'course_category_code' => 'TRAIN',
                        'course_category' => 'หมวดการฝึกงาน',
                    ],
                ],
            ],
        ]);

        // Student A: passed fixed 02204111 + only 1 of 2 courses in SPEC-ELECTIVE-POOL -> partial + off_plan
        $studentPartial = $this->insertStudent([
            'student_code' => '6520500301',
            'entry_year' => 2022,
            'study_year' => 1,
            'study_semester' => 1,
            'study_plan_id' => 7,
        ]);
        $store->write(StudentDataPaths::gradeAttempts($studentPartial), [
            'source_import_id' => 1,
            'grade_attempts' => [
                [
                    'course_code' => '02204111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'A',
                    'grade_point' => 4.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '02204421',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'B+',
                    'grade_point' => 3.5,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
            ],
        ]);

        // Student B: completed fixed + both SPEC-ELECTIVE-POOL + leftover outside-plan course fills FREE slot; TRAIN ungraded -> on_plan!
        $studentComplete = $this->insertStudent([
            'student_code' => '6520500302',
            'entry_year' => 2022,
            'study_year' => 1,
            'study_semester' => 2,
            'study_plan_id' => 7,
        ]);
        $store->write(StudentDataPaths::gradeAttempts($studentComplete), [
            'source_import_id' => 1,
            'grade_attempts' => [
                [
                    'course_code' => '02204111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'A',
                    'grade_point' => 4.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '02204421',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'A',
                    'grade_point' => 4.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '02204422',
                    'academic_year' => 2022,
                    'semester' => 'ภาคต้น',
                    'semester_order' => 1,
                    'study_year' => 1,
                    'grade_letter' => 'B',
                    'grade_point' => 3.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => true,
                ],
                [
                    'course_code' => '09999111',
                    'academic_year' => 2022,
                    'semester' => 'ภาคปลาย',
                    'semester_order' => 2,
                    'study_year' => 1,
                    'grade_letter' => 'A',
                    'grade_point' => 4.0,
                    'enrollment_type' => 'credit',
                    'credit' => 3,
                    '_is_in_plan' => false,
                ],
            ],
        ]);

        $snapshots = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-term-snapshots')
            ->assertOk()
            ->json('data.items'));

        $this->assertSame('off_plan', $snapshots->where('student_id', $studentPartial)->first()['plan_status']);
        $this->assertSame('on_plan', $snapshots->where('student_id', $studentComplete)->where('is_latest_term', true)->first()['plan_status']);

        $fulfillments = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-plan-fulfillments')
            ->assertOk()
            ->json('data.items'));

        $partialRows = $fulfillments->where('student_id', $studentPartial)->keyBy('slot_code');
        $this->assertSame('partial', $partialRows['SPEC-ELECTIVE-POOL']['plan_course_status']);
        $this->assertSame(3, $partialRows['SPEC-ELECTIVE-POOL']['completed_credit']);
        $this->assertSame(3, $partialRows['SPEC-ELECTIVE-POOL']['remaining_credit']);
        $this->assertFalse($partialRows['SPEC-ELECTIVE-POOL']['is_on_plan']);
        $this->assertFalse($partialRows->has('TRAIN'));

        $completeRows = $fulfillments->where('student_id', $studentComplete)->keyBy('slot_code');
        $this->assertSame('passed', $completeRows['SPEC-ELECTIVE-POOL']['plan_course_status']);
        $this->assertSame(6, $completeRows['SPEC-ELECTIVE-POOL']['completed_credit']);
        $this->assertSame(0, $completeRows['SPEC-ELECTIVE-POOL']['remaining_credit']);
        $this->assertSame(2, $completeRows['SPEC-ELECTIVE-POOL']['matched_course_count']);
        $this->assertSame('02204421,02204422', $completeRows['SPEC-ELECTIVE-POOL']['matched_course_codes']);
        $this->assertSame('free_elective', $completeRows['KPS-FREE-ELECTIVE-NONGE-2569']['slot_type']);
        $this->assertSame('passed', $completeRows['KPS-FREE-ELECTIVE-NONGE-2569']['plan_course_status']);
        $this->assertSame('09999111', $completeRows['KPS-FREE-ELECTIVE-NONGE-2569']['matched_course_codes']);
        $this->assertFalse($completeRows->has('TRAIN'));

        $courses = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-courses')
            ->assertOk()
            ->json('data.items'))
            ->where('student_id', $studentComplete)
            ->keyBy('course_code');

        $this->assertSame('free_elective', $courses['09999111']['allocation_type']);
        $this->assertSame('7:item:103', $courses['09999111']['plan_slot_key']);
    }

    public function test_students_and_term_snapshots_export_student_sub_status(): void
    {
        $resignedSubStatusId = (int) DB::table('student_sub_statuses')
            ->where('student_status_id', 3)
            ->where('sub_status_name', 'ลาออก')
            ->value('id');

        $studentId = $this->insertStudent([
            'student_code' => '6520500401',
            'entry_year' => 2022,
            'study_year' => 2,
            'study_semester' => 1,
            'student_status_id' => 3,
            'student_sub_status_id' => $resignedSubStatusId,
        ]);

        $studentRow = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/students')
            ->assertOk()
            ->json('data.items'))
            ->firstWhere('id', $studentId);

        $this->assertSame(3, $studentRow['student_status_id']);
        $this->assertSame('พ้นสภาพนิสิต', $studentRow['student_status_name']);
        $this->assertSame($resignedSubStatusId, $studentRow['student_sub_status_id']);
        $this->assertSame('ลาออก', $studentRow['student_sub_status_name']);

        $snapshotRow = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/student-term-snapshots')
            ->assertOk()
            ->json('data.items'))
            ->firstWhere('student_id', $studentId);

        $this->assertSame('พ้นสภาพนิสิต', $snapshotRow['student_status_name']);
        $this->assertSame($resignedSubStatusId, $snapshotRow['student_sub_status_id']);
        $this->assertSame('ลาออก', $snapshotRow['student_sub_status_name']);
    }

    public function test_real_cmis_study_plan_fixture_exports_unique_slot_keys(): void
    {
        $store = app(LocalJsonFileStore::class);
        $realPlan = json_decode(
            file_get_contents(__DIR__.'/../Fixtures/grade_generator/study_plan_3_courses.json'),
            true,
        );
        $store->write('data/study_plans/3/categories.json', [
            'data' => [['id' => 2843, 'code' => 'TRAIN', 'requirement_unit' => 'hours', 'children' => []]],
        ]);
        $store->write('data/study_plans/3/courses.json', $realPlan);

        $slots = collect($this->withHeaders(['X-API-KEY' => self::API_KEY])
            ->getJson(self::BASE.'/plan-slots')
            ->assertOk()
            ->json('data.items'));

        $keys = $slots->pluck('source_slot_key');
        $this->assertSame($keys->count(), $keys->unique()->count(), 'All source_slot_key values must be unique');
        $this->assertCount(3, $slots->where('slot_code', '01355XXX'));
        $this->assertCount(2, $slots->where('slot_code', 'GE64-ENTREPRENEUR'));
        $this->assertCount(3, $slots->where('slot_code', 'SPEC-ELECTIVE-POOL'));
        $this->assertCount(2, $slots->where('slot_code', 'KPS-FREE-ELECTIVE-NONGE-2569'));
        $this->assertSame('free_elective', $slots->where('slot_code', 'KPS-FREE-ELECTIVE-NONGE-2569')->first()['slot_type']);
        $this->assertSame('hours', $slots->where('slot_code', 'TRAIN')->first()['slot_type']);
    }

    private function seedGeoAndSchool(): void
    {
        DB::table('provinces')->insert(['id' => 1, 'province_name' => 'นครปฐม']);
        DB::table('districts')->insert(['id' => 1, 'province_id' => 1, 'district_name' => 'กำแพงแสน']);
        DB::table('subdistricts')->insert(['id' => 1, 'district_id' => 1, 'subdistrict_name' => 'กำแพงแสน', 'postal_code' => '73140']);
        DB::table('high_schools')->insert([
            'id' => 10,
            'school_name' => 'โรงเรียนทดสอบ',
            'subdistrict_id' => 1,
            'latitude' => 14.02,
            'longitude' => 99.98,
            'status' => 'active',
            ...$this->auditColumns(),
        ]);
    }

    private function seedSyncAndImportTypes(): void
    {
        DB::table('sync_types')->insertOrIgnore([
            ['id' => 1, 'sync_type' => 'คณะ'],
            ['id' => 2, 'sync_type' => 'ภาควิชา'],
            ['id' => 3, 'sync_type' => 'ปฏิทินการศึกษา'],
            ['id' => 4, 'sync_type' => 'แผนการเรียน'],
        ]);
        DB::table('import_types')->insertOrIgnore([
            ['id' => 1, 'type' => 'student', 'status' => 'active', ...$this->auditColumns()],
            ['id' => 2, 'type' => 'grade', 'status' => 'active', ...$this->auditColumns()],
        ]);
    }

    private function seedStudyPlan(int $studyPlanId, int $totalCredits): void
    {
        $store = app(LocalJsonFileStore::class);
        $store->write("data/study_plans/{$studyPlanId}/categories.json", [
            'data' => [
                [
                    'id' => 900,
                    'requirement_unit' => 'hours',
                    'children' => [],
                ],
            ],
        ]);
        $store->write("data/study_plans/{$studyPlanId}/courses.json", [
            [
                'curriculum_plan_id' => $studyPlanId,
                'total_credits_min' => $totalCredits,
                'data' => [
                    [
                        'course_code' => '02204111',
                        'course_name' => 'คณิตศาสตร์ดิสครีต',
                        'credit' => 3,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                        'course_group' => 'วิชาแกน',
                    ],
                    [
                        'course_code' => '02204112',
                        'course_name' => 'การโปรแกรมเบื้องต้น',
                        'credit' => 3,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 2,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                        'course_group' => 'วิชาแกน',
                    ],
                    [
                        'course_code' => '02204399',
                        'course_name' => 'ฝึกงาน',
                        'credit' => 200,
                        'curriculum_structure_node_id' => 900,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 2,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                        'course_group' => 'ฝึกงาน',
                    ],
                    [
                        'course_code' => '01355XXX',
                        'course_name' => 'วิชาภาษาอังกฤษเลือก',
                        'credit' => 3,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2565,
                        'course_category' => 'หมวดวิชาศึกษาทั่วไป',
                    ],
                    [
                        'course_code' => 'TRAIN',
                        'course_name' => 'หมวดการฝึกงาน',
                        'credit' => 240,
                        'curriculum_structure_node_id' => 900,
                        'plan_study_year' => 1,
                        'plan_semester_order' => 2,
                        'plan_year_be' => 2565,
                        'course_category_code' => 'TRAIN',
                        'course_category' => 'หมวดการฝึกงาน',
                    ],
                    [
                        'course_code' => '02204211',
                        'course_name' => 'โครงสร้างข้อมูล',
                        'credit' => 3,
                        'plan_study_year' => 2,
                        'plan_semester_order' => 1,
                        'plan_year_be' => 2566,
                        'course_category' => 'หมวดวิชาเฉพาะ',
                    ],
                ],
            ],
        ]);
    }
}
