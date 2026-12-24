<?php

namespace App\Services\Dw;

use App\Constants\StudySemester;
use App\Contracts\CmisApi;
use App\Models\AdmissionChannel;
use App\Models\HighSchool;
use App\Models\Student;
use App\Models\SystemDepartment;
use App\Services\AcademicCalendars\AcademicCalendarJsonStore;
use App\Services\Grades\Generation\GradeValues;
use App\Services\Grades\Generation\PlanSlots;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use App\Services\StudyPlans\StudentStudyPlanStore;
use App\Services\StudyPlans\StudyPlanPayload;
use Illuminate\Support\Facades\DB;
use Throwable;

class DwDimensionExportService
{
    public function __construct(
        private readonly CmisApi $cmisApi,
        private readonly LocalJsonFileStore $jsonFiles,
        private readonly StudyPlanPayload $studyPlanPayload,
        private readonly StudentStudyPlanStore $studyPlans,
        private readonly AcademicCalendarJsonStore $calendarStore,
    ) {}

    public function departments(): array
    {
        $items = SystemDepartment::withInactive()
            ->with(['systemFaculty' => fn ($query) => $query->withInactive()])
            ->orderBy('id')
            ->get()
            ->map(fn (SystemDepartment $department): array => [
                'id' => (int) $department->id,
                'th_name' => $department->th_name,
                'en_name' => $department->en_name,
                'th_short_name' => $department->th_short_name,
                'en_short_name' => $department->en_short_name,
                'status' => $department->status,
                'system_faculty_id' => (int) $department->system_faculty_id,
                'faculty' => $department->systemFaculty === null ? null : [
                    'id' => (int) $department->systemFaculty->id,
                    'th_name' => $department->systemFaculty->th_name,
                    'en_name' => $department->systemFaculty->en_name,
                    'th_short_name' => $department->systemFaculty->th_short_name,
                    'en_short_name' => $department->systemFaculty->en_short_name,
                    'status' => $department->systemFaculty->status,
                ],
                'updated_at' => $department->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function curriculums(bool $includeCmis = true): array
    {
        $cmisAvailable = false;
        $cmisById = [];

        if ($includeCmis) {
            try {
                foreach ($this->cmisApi->getCurriculums() as $curriculum) {
                    if (is_array($curriculum) && isset($curriculum['id'])) {
                        $cmisById[(int) $curriculum['id']] = $curriculum;
                    }
                }
                $cmisAvailable = true;
            } catch (Throwable) {
                $cmisAvailable = false;
            }
        }

        $studentPairs = Student::withTrashed()
            ->select([
                'curriculum_id',
                'curriculum_code',
                'study_plan_id',
                'study_plan_name_th',
                'system_department_id',
                'is_international',
            ])
            ->distinct()
            ->orderBy('curriculum_id')
            ->orderBy('study_plan_id')
            ->get();

        $curriculums = [];
        $studyPlans = [];

        foreach ($cmisById as $id => $cmisCurriculum) {
            $curriculums[$id] = [
                'curriculum_id' => $id,
                'curriculum_code' => $cmisCurriculum['code'] ?? null,
                'curriculum_name_th' => $cmisCurriculum['name_th'] ?? null,
                'curriculum_name_en' => $cmisCurriculum['name_en'] ?? null,
                'degree_short_th' => $cmisCurriculum['degree_short_th'] ?? null,
                'revision_year_be' => isset($cmisCurriculum['revision_year']) ? (int) $cmisCurriculum['revision_year'] : null,
                'start_year_be' => isset($cmisCurriculum['start_year']) ? (int) $cmisCurriculum['start_year'] : null,
                'duration_years' => isset($cmisCurriculum['duration_years']) ? (int) $cmisCurriculum['duration_years'] : null,
                'total_credits_min' => isset($cmisCurriculum['total_credits_min']) ? (int) $cmisCurriculum['total_credits_min'] : null,
                'is_international' => (bool) ($cmisCurriculum['is_international'] ?? false),
                'system_department_id' => null,
            ];
        }

        foreach ($studentPairs as $pair) {
            $curriculumId = (int) $pair->curriculum_id;
            $studyPlanId = (int) $pair->study_plan_id;
            $totalCredits = $this->totalCreditsForPlan($studyPlanId);

            if (! isset($curriculums[$curriculumId])) {
                $curriculums[$curriculumId] = [
                    'curriculum_id' => $curriculumId,
                    'curriculum_code' => $pair->curriculum_code,
                    'curriculum_name_th' => null,
                    'curriculum_name_en' => null,
                    'degree_short_th' => null,
                    'revision_year_be' => null,
                    'start_year_be' => null,
                    'duration_years' => null,
                    'total_credits_min' => $totalCredits,
                    'is_international' => (bool) $pair->is_international,
                    'system_department_id' => (int) $pair->system_department_id,
                ];
            } else {
                $curriculums[$curriculumId]['curriculum_code'] ??= $pair->curriculum_code;
                $curriculums[$curriculumId]['total_credits_min'] ??= $totalCredits;
                $curriculums[$curriculumId]['system_department_id'] ??= (int) $pair->system_department_id;
            }

            if ($studyPlanId > 0 && ! isset($studyPlans[$studyPlanId])) {
                $studyPlans[$studyPlanId] = [
                    'study_plan_id' => $studyPlanId,
                    'curriculum_id' => $curriculumId,
                    'curriculum_code' => $curriculums[$curriculumId]['curriculum_code'],
                    'study_plan_name_th' => $pair->study_plan_name_th,
                    'total_credits_min' => $totalCredits,
                    'system_department_id' => (int) $pair->system_department_id,
                ];
            }
        }

        ksort($curriculums);
        ksort($studyPlans);

        return [
            'curriculums' => array_values($curriculums),
            'study_plans' => array_values($studyPlans),
            'meta' => [
                'curriculums_total' => count($curriculums),
                'study_plans_total' => count($studyPlans),
                'cmis_available' => $cmisAvailable,
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function academicTerms(): array
    {
        $terms = [];

        foreach ($this->calendarStore->all() as $calendar) {
            $academicYearCe = (int) $calendar['academic_year'];

            foreach ($calendar['payload']['terms'] ?? [] as $term) {
                if (! is_array($term)) {
                    continue;
                }

                $semester = $this->semesterFromCalendarTerm($term);

                if ($semester === null) {
                    continue;
                }

                $this->registerTerm($terms, $academicYearCe, $semester);
            }
        }

        $entryYears = Student::withTrashed()
            ->whereNotNull('entry_year')
            ->distinct()
            ->pluck('entry_year');

        foreach ($entryYears as $entryYear) {
            if (is_numeric($entryYear) && (int) $entryYear >= 1900) {
                $this->registerTerm($terms, (int) $entryYear, StudySemester::FIRST);
            }
        }

        $attemptDir = dirname(StudentDataPaths::gradeAttempts(0));

        foreach ($this->jsonFiles->files($attemptDir) as $path) {
            try {
                $decoded = $this->jsonFiles->read($path);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if (! is_array($decoded)) {
                continue;
            }

            $attempts = array_is_list($decoded) ? $decoded : ($decoded['grade_attempts'] ?? []);

            if (! is_array($attempts)) {
                continue;
            }

            foreach ($attempts as $attempt) {
                if (! is_array($attempt)) {
                    continue;
                }

                $year = (int) ($attempt['academic_year'] ?? 0);
                $semester = (int) ($attempt['semester_order'] ?? 0);

                if ($year >= 1900 && in_array($semester, StudySemester::values(), true)) {
                    $this->registerTerm($terms, $year, $semester);
                }
            }
        }

        ksort($terms, SORT_NUMERIC);
        $items = array_values($terms);

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function schools(): array
    {
        $items = HighSchool::query()
            ->with('subdistrict.district.province')
            ->orderBy('id')
            ->get()
            ->map(function (HighSchool $school): array {
                $subdistrict = $school->subdistrict;
                $district = $subdistrict?->district;
                $province = $district?->province;

                return [
                    'id' => (int) $school->id,
                    'school_name' => $school->school_name,
                    'subdistrict_id' => $school->subdistrict_id,
                    'subdistrict_name' => $subdistrict?->subdistrict_name,
                    'postal_code' => $subdistrict?->postal_code,
                    'district_id' => $district === null ? null : (int) $district->id,
                    'district_name' => $district?->district_name,
                    'province_id' => $province === null ? null : (int) $province->id,
                    'province_name' => $province?->province_name,
                    'latitude' => $school->latitude,
                    'longitude' => $school->longitude,
                    'status' => $school->status,
                    'updated_at' => $school->updated_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function admissionChannels(): array
    {
        $items = AdmissionChannel::query()
            ->orderBy('id')
            ->get()
            ->map(fn (AdmissionChannel $channel): array => [
                'id' => (int) $channel->id,
                'channel_name' => $channel->channel_name,
                'status' => $channel->status,
                'updated_at' => $channel->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function advisors(bool $includeCmis = false): array
    {
        $rows = DB::table('students')
            ->whereNotNull('teacher_id')
            ->where('teacher_id', '<>', '')
            ->groupBy('teacher_id')
            ->selectRaw('teacher_id, MAX(teacher_full_name) AS teacher_full_name, MIN(system_department_id) AS primary_department_id, COUNT(*) AS student_count')
            ->orderBy('teacher_id')
            ->get();

        $advisors = [];

        foreach ($rows as $row) {
            $id = trim((string) $row->teacher_id);

            if ($id === '') {
                continue;
            }

            $advisors[$id] = [
                'teacher_id' => $id,
                'teacher_full_name' => $row->teacher_full_name,
                'primary_department_id' => $row->primary_department_id === null ? null : (int) $row->primary_department_id,
                'student_count' => (int) $row->student_count,
                'source' => 'students',
            ];
        }

        $cmisAvailable = null;

        if ($includeCmis) {
            $curriculumIds = Student::withTrashed()
                ->whereNotNull('curriculum_id')
                ->distinct()
                ->pluck('curriculum_id');

            $cmisAvailable = true;

            foreach ($curriculumIds as $curriculumId) {
                try {
                    foreach ($this->cmisApi->getCurriculumPersonnel((int) $curriculumId) as $person) {
                        if (! is_array($person) || empty($person['external_id'])) {
                            continue;
                        }

                        $externalId = trim((string) $person['external_id']);

                        if (! isset($advisors[$externalId])) {
                            $advisors[$externalId] = [
                                'teacher_id' => $externalId,
                                'teacher_full_name' => $person['full_name'] ?? $externalId,
                                'primary_department_id' => null,
                                'student_count' => 0,
                                'source' => 'cmis',
                            ];
                        } elseif (empty($advisors[$externalId]['teacher_full_name']) && ! empty($person['full_name'])) {
                            $advisors[$externalId]['teacher_full_name'] = $person['full_name'];
                        }
                    }
                } catch (Throwable) {
                    $cmisAvailable = false;
                }
            }
        }

        ksort($advisors);
        $items = array_values($advisors);

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'cmis_available' => $cmisAvailable,
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function subjects(): array
    {
        $subjects = [];

        foreach ($this->jsonFiles->disk()->directories('data/study_plans') as $directory) {
            $planIdRaw = basename($directory);

            if (! ctype_digit($planIdRaw)) {
                continue;
            }

            $studyPlanId = (int) $planIdRaw;
            $payload = $this->studyPlans->getCourses($studyPlanId);

            if (! is_array($payload)) {
                continue;
            }

            try {
                [$planRows] = $this->studyPlanPayload->coursesAndTotalCredits($payload, $studyPlanId);
                $hourNodeIds = $this->studyPlans->hourRequirementNodeIds($studyPlanId);
                $planRows = PlanSlots::withCreditUnits($planRows, $hourNodeIds);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            foreach ($planRows as $slot) {
                if (! is_array($slot)) {
                    continue;
                }

                if (PlanSlots::isFixed($slot)) {
                    $code = GradeValues::normalizeCode($slot['course_code'] ?? '');
                    $this->registerSubject($subjects, $code, $slot, $studyPlanId, true);
                }

                foreach (($slot['courses'] ?? []) as $nestedCourse) {
                    if (! is_array($nestedCourse)) {
                        continue;
                    }

                    $code = GradeValues::normalizeCode($nestedCourse['course_code'] ?? '');

                    if (preg_match('/^\d{8}$/', $code) === 1) {
                        $this->registerSubject($subjects, $code, [
                            ...$slot,
                            ...$nestedCourse,
                        ], $studyPlanId, false);
                    }
                }
            }
        }

        ksort($subjects);
        $items = array_values($subjects);

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function planSlots(): array
    {
        $items = [];

        foreach ($this->jsonFiles->disk()->directories('data/study_plans') as $directory) {
            $planIdRaw = basename($directory);

            if (! ctype_digit($planIdRaw)) {
                continue;
            }

            $studyPlanId = (int) $planIdRaw;
            $payload = $this->studyPlans->getCourses($studyPlanId);

            if (! is_array($payload)) {
                continue;
            }

            try {
                $selectedPlan = $this->studyPlanPayload->selected($payload, $studyPlanId);
                [$planRows] = $this->studyPlanPayload->coursesAndTotalCredits($payload, $studyPlanId);
                $hourNodeIds = $this->studyPlans->hourRequirementNodeIds($studyPlanId);
                $annotatedRows = DwPlanSlotHelper::annotateSlots(
                    $studyPlanId,
                    PlanSlots::withCreditUnits($planRows, $hourNodeIds),
                );
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            $curriculumId = isset($selectedPlan['curriculum_id']) && is_numeric($selectedPlan['curriculum_id'])
                ? (int) $selectedPlan['curriculum_id']
                : null;

            foreach ($annotatedRows as $slot) {
                $hasYear = isset($slot['plan_study_year']) && is_numeric($slot['plan_study_year']);
                $hasSemester = isset($slot['plan_semester_order']) && is_numeric($slot['plan_semester_order']);

                if (! $hasYear && ! $hasSemester) {
                    continue;
                }

                $items[] = [
                    'source_slot_key' => $slot['_source_slot_key'],
                    'source_slot_id' => $slot['_source_slot_id'],
                    'study_plan_id' => $studyPlanId,
                    'curriculum_id' => $curriculumId,
                    'slot_type' => $slot['_slot_type'],
                    'slot_code' => $slot['_slot_code'],
                    'slot_name_th' => (string) ($slot['course_name'] ?? $slot['_slot_code']),
                    'subject_code' => $slot['_subject_code'],
                    'course_category' => $slot['course_category'] ?? null,
                    'course_sub_category' => $slot['course_sub_category'] ?? null,
                    'course_group' => $slot['course_group'] ?? ($slot['course_sub_category'] ?? ($slot['course_category'] ?? null)),
                    'planned_year' => $hasYear ? max(1, (int) $slot['plan_study_year']) : 1,
                    'planned_semester' => $hasSemester ? max(1, (int) $slot['plan_semester_order']) : 1,
                    'required_credit' => is_numeric($slot['credit'] ?? null) ? GradeValues::number($slot['credit']) : 0,
                    'credit_unit' => $slot['credit_unit'] ?? 'credits',
                ];
            }
        }

        usort($items, static fn (array $left, array $right): int => [
            $left['study_plan_id'],
            $left['planned_year'],
            $left['planned_semester'],
            $left['source_slot_key'],
        ] <=> [
            $right['study_plan_id'],
            $right['planned_year'],
            $right['planned_semester'],
            $right['source_slot_key'],
        ]);

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    public function grades(): array
    {
        $items = [
            ['grade_key' => 0, 'grade_letter' => 'NONE', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 1, 'grade_letter' => 'A', 'grade_point' => 4.00, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 2, 'grade_letter' => 'B+', 'grade_point' => 3.50, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 3, 'grade_letter' => 'B', 'grade_point' => 3.00, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 4, 'grade_letter' => 'C+', 'grade_point' => 2.50, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 5, 'grade_letter' => 'C', 'grade_point' => 2.00, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 6, 'grade_letter' => 'D+', 'grade_point' => 1.50, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 7, 'grade_letter' => 'D', 'grade_point' => 1.00, 'is_pass' => true, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 8, 'grade_letter' => 'F', 'grade_point' => 0.00, 'is_pass' => false, 'counts_in_gpa' => true, 'is_withdrawn' => false],
            ['grade_key' => 9, 'grade_letter' => 'W', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => true],
            ['grade_key' => 10, 'grade_letter' => 'P', 'grade_point' => null, 'is_pass' => true, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 11, 'grade_letter' => 'NP', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 12, 'grade_letter' => 'S', 'grade_point' => null, 'is_pass' => true, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 13, 'grade_letter' => 'U', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 14, 'grade_letter' => 'I', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => false],
            ['grade_key' => 99, 'grade_letter' => '?', 'grade_point' => null, 'is_pass' => false, 'counts_in_gpa' => false, 'is_withdrawn' => false],
        ];

        return [
            'items' => $items,
            'meta' => [
                'total' => count($items),
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    private function totalCreditsForPlan(int $studyPlanId): ?int
    {
        if ($studyPlanId < 1) {
            return null;
        }

        $payload = $this->studyPlans->getCourses($studyPlanId);

        if (! is_array($payload)) {
            return null;
        }

        try {
            [, $totalCredits] = $this->studyPlanPayload->coursesAndTotalCredits($payload, $studyPlanId);

            return $totalCredits > 0 ? (int) $totalCredits : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function semesterFromCalendarTerm(array $term): ?int
    {
        $code = strtolower(trim((string) ($term['code'] ?? '')));

        if (in_array($code, ['1', 'first'], true)) {
            return StudySemester::FIRST;
        }

        if (in_array($code, ['2', 'second'], true)) {
            return StudySemester::SECOND;
        }

        if (in_array($code, ['3', 'summer'], true)) {
            return StudySemester::SUMMER;
        }

        $nameTh = trim((string) ($term['nameTh'] ?? ''));

        return $nameTh !== '' ? StudySemester::fromInput($nameTh) : null;
    }

    private function registerTerm(array &$terms, int $academicYearCe, int $semester): void
    {
        $academicYearBe = $academicYearCe >= 2400 ? $academicYearCe : $academicYearCe + 543;
        $yearCe = $academicYearBe - 543;
        $termOrder = ($academicYearBe * 10) + $semester;

        $terms[$termOrder] ??= [
            'term_order' => $termOrder,
            'academic_year' => $yearCe,
            'academic_year_be' => $academicYearBe,
            'semester' => $semester,
            'semester_name_th' => StudySemester::nameTh($semester),
            'term_label' => "{$semester}/{$academicYearBe}",
        ];
    }

    private function registerSubject(
        array &$subjects,
        string $code,
        array $source,
        int $studyPlanId,
        bool $isFixed,
    ): void {
        if (preg_match('/^\d{8}$/', $code) !== 1) {
            return;
        }

        if (! isset($subjects[$code])) {
            $subjects[$code] = [
                'course_code' => $code,
                'course_name' => $source['course_name'] ?? $code,
                'credit' => is_numeric($source['credit'] ?? null) ? GradeValues::number($source['credit']) : 0,
                'credit_unit' => $source['credit_unit'] ?? 'credits',
                'course_category' => $source['course_category'] ?? null,
                'course_sub_category' => $source['course_sub_category'] ?? null,
                'course_group' => $source['course_group'] ?? ($source['course_sub_category'] ?? ($source['course_category'] ?? null)),
                'course_requirement' => $isFixed ? 'รายวิชาบังคับ' : 'รายวิชาเลือกในกลุ่ม',
                'study_plan_ids' => [$studyPlanId],
            ];

            return;
        }

        if (! in_array($studyPlanId, $subjects[$code]['study_plan_ids'], true)) {
            $subjects[$code]['study_plan_ids'][] = $studyPlanId;
            sort($subjects[$code]['study_plan_ids']);
        }
    }
}
