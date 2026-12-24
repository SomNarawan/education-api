<?php

namespace App\Services\Dw;

use App\Constants\StudySemester;
use App\Models\Student;
use App\Services\Grades\Generation\CourseAllocator;
use App\Services\Grades\Generation\GradeAttemptStore;
use App\Services\Grades\Generation\GradeValues;
use App\Services\Grades\Generation\PlanSlots;
use App\Services\Grades\Generation\StudyYearResolver;
use App\Services\StudyPlans\StudentStudyPlanStore;
use App\Services\StudyPlans\StudyPlanPayload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

class DwFactExportService
{
    /** @var array<int, array<int, array<string, mixed>>|null> */
    private array $planRowsCache = [];

    public function __construct(
        private readonly GradeAttemptStore $attemptStore,
        private readonly StudyYearResolver $studyYears,
        private readonly StudentStudyPlanStore $studyPlans,
        private readonly StudyPlanPayload $studyPlanPayload,
        private readonly CourseAllocator $allocator,
    ) {}

    public function students(
        int $afterId,
        int $perPage,
        ?string $updatedSince,
        bool $includeDeleted,
    ): array {
        $batch = $this->fetchStudentBatch(
            $afterId,
            $perPage,
            $updatedSince,
            $includeDeleted,
            [
                'title',
                'studentStatus',
                'studentSubStatus',
                'admissionChannel',
                'highSchool.subdistrict.district.province',
                'systemDepartment' => fn ($query) => $query->withInactive(),
            ],
        );

        $items = $batch['students']->map(function (Student $student): array {
            $entryYear = $student->entry_year !== null ? (int) $student->entry_year : null;
            $entryYearBe = $entryYear !== null ? $entryYear + 543 : null;
            $highSchool = $student->highSchool;
            $province = $highSchool?->subdistrict?->district?->province;

            return [
                'id' => (int) $student->id,
                'student_code' => (string) $student->student_code,
                'title_id' => $student->title_id !== null ? (int) $student->title_id : null,
                'title_abbr_th' => $student->title?->title_abbr_th,
                'first_name_th' => $student->first_name_th,
                'last_name_th' => $student->last_name_th,
                'first_name_en' => $student->first_name_en,
                'last_name_en' => $student->last_name_en,
                'cohort_year' => $this->cohortYear((string) $student->student_code),
                'entry_year' => $entryYear,
                'entry_year_be' => $entryYearBe,
                'admission_term_order' => $entryYearBe !== null ? ($entryYearBe * 10) + StudySemester::FIRST : null,
                'study_year' => $student->study_year !== null ? (int) $student->study_year : null,
                'study_semester' => $student->study_semester !== null ? (int) $student->study_semester : null,
                'student_status_id' => $student->student_status_id !== null ? (int) $student->student_status_id : null,
                'student_status_name' => $student->studentStatus?->status_name,
                'student_sub_status_id' => $student->student_sub_status_id !== null ? (int) $student->student_sub_status_id : null,
                'student_sub_status_name' => $student->studentSubStatus?->sub_status_name,
                'system_department_id' => $student->system_department_id !== null ? (int) $student->system_department_id : null,
                'curriculum_id' => $student->curriculum_id !== null ? (int) $student->curriculum_id : null,
                'curriculum_code' => $student->curriculum_code,
                'study_plan_id' => $student->study_plan_id !== null ? (int) $student->study_plan_id : null,
                'study_plan_name_th' => $student->study_plan_name_th,
                'is_international' => (bool) $student->is_international,
                'admission_channel_id' => $student->admission_channel_id !== null ? (int) $student->admission_channel_id : null,
                'admission_channel_name' => $student->admissionChannel?->channel_name,
                'high_school_id' => $student->high_school_id !== null ? (int) $student->high_school_id : null,
                'high_school_name' => $highSchool?->school_name,
                'high_school_province_name' => $province?->province_name,
                'teacher_id' => $student->teacher_id,
                'teacher_full_name' => $student->teacher_full_name,
                'gpa' => $student->gpa !== null ? (float) $student->gpa : null,
                'gpax' => $student->gpax !== null ? (float) $student->gpax : null,
                'passed_credits' => $student->passed_credits !== null ? (int) $student->passed_credits : null,
                'not_passed_credits' => $student->not_passed_credits !== null ? (int) $student->not_passed_credits : null,
                'overed_credits' => $student->overed_credits !== null ? (int) $student->overed_credits : null,
                'created_at' => $student->created_at?->toIso8601String(),
                'updated_at' => $student->updated_at?->toIso8601String(),
                'deleted_at' => $student->deleted_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'items' => $items,
            'meta' => $batch['meta'],
        ];
    }

    public function studentCourses(
        int $afterId,
        int $perPage,
        ?string $updatedSince,
        bool $includeDeleted,
    ): array {
        $batch = $this->fetchStudentBatch($afterId, $perPage, $updatedSince, $includeDeleted);
        $items = [];

        foreach ($batch['students'] as $student) {
            $attempts = $this->sortedAttempts((int) $student->id);

            if ($attempts === []) {
                continue;
            }

            $sourceImportId = $this->attemptStore->sourceImportId((int) $student->id);
            $planRows = $this->planRowsForStudent($student);
            $creditUnitByCode = $this->creditUnitMap($planRows ?? []);
            $assigned = [];

            if ($planRows !== null && $planRows !== []) {
                [, $assigned] = $this->allocateAttempts($planRows, $attempts);
            }

            $totalAttemptsByCourse = [];

            foreach ($attempts as $attempt) {
                $code = GradeValues::normalizeCode($attempt['course_code'] ?? '');
                $totalAttemptsByCourse[$code] = ($totalAttemptsByCourse[$code] ?? 0) + 1;
            }

            $seenByCourse = [];
            $cohortYear = $this->cohortYear((string) $student->student_code);

            foreach ($attempts as $attempt) {
                $code = GradeValues::normalizeCode($attempt['course_code'] ?? '');
                $attemptNo = ($seenByCourse[$code] ?? 0) + 1;
                $seenByCourse[$code] = $attemptNo;
                $academicYearCe = (int) ($attempt['academic_year'] ?? 0);
                $academicYearBe = $academicYearCe + 543;
                $semesterOrder = (int) ($attempt['semester_order'] ?? 0);

                $items[] = [
                    'student_id' => (int) $student->id,
                    'student_code' => (string) $student->student_code,
                    'curriculum_id' => $student->curriculum_id !== null ? (int) $student->curriculum_id : null,
                    'study_plan_id' => $student->study_plan_id !== null ? (int) $student->study_plan_id : null,
                    'cohort_year' => $cohortYear,
                    'course_code' => $code,
                    'academic_year' => $academicYearCe,
                    'academic_year_be' => $academicYearBe,
                    'semester' => $semesterOrder,
                    'semester_name' => $attempt['semester'] ?? StudySemester::nameTh($semesterOrder),
                    'term_order' => ($academicYearBe * 10) + $semesterOrder,
                    'grade_letter' => (string) ($attempt['grade_letter'] ?? ''),
                    'grade_point' => $attempt['grade_point'] !== null ? (float) $attempt['grade_point'] : null,
                    'enrollment_type' => $attempt['enrollment_type'] ?? 'credit',
                    'credit' => is_numeric($attempt['credit'] ?? null) ? GradeValues::number($attempt['credit']) : 0,
                    'credit_unit' => $creditUnitByCode[$code] ?? 'credits',
                    'attempt_no' => $attemptNo,
                    'is_latest_attempt' => $attemptNo === $totalAttemptsByCourse[$code],
                    'is_in_plan' => (bool) ($attempt['_is_in_plan'] ?? true),
                    'plan_slot_key' => isset($assigned[$code])
                        ? (string) $assigned[$code]['slot']['_source_slot_key']
                        : null,
                    'allocation_type' => isset($assigned[$code])
                        ? (string) $assigned[$code]['slot']['_slot_type']
                        : (($attempt['_is_in_plan'] ?? true) ? 'over_plan' : 'outside_plan'),
                    'source_import_id' => $sourceImportId,
                    'student_updated_at' => $student->updated_at?->toIso8601String(),
                    'student_deleted_at' => $student->deleted_at?->toIso8601String(),
                ];
            }
        }

        return [
            'items' => $items,
            'meta' => [
                ...$batch['meta'],
                'item_count' => count($items),
            ],
        ];
    }

    public function studentTermSnapshots(
        int $afterId,
        int $perPage,
        ?string $updatedSince,
        bool $includeDeleted,
    ): array {
        $batch = $this->fetchStudentBatch(
            $afterId,
            $perPage,
            $updatedSince,
            $includeDeleted,
            ['studentStatus', 'studentSubStatus'],
        );
        $items = [];

        foreach ($batch['students'] as $student) {
            $attempts = $this->sortedAttempts((int) $student->id);
            $cohortYear = $this->cohortYear((string) $student->student_code);
            $entryYearCe = $this->studyYears->studentEntryYear($student->entry_year, (string) $student->student_code);

            if ($attempts === []) {
                if ($entryYearCe !== null) {
                    $studyYear = max(1, (int) ($student->study_year ?? 1));
                    $studySemester = (int) ($student->study_semester ?? StudySemester::FIRST);
                    $termYearCe = $entryYearCe + $studyYear - 1;
                    $termYearBe = $termYearCe + 543;
                    $passedCredits = (int) ($student->passed_credits ?? 0);
                    $rawGpax = $student->gpax !== null ? (float) $student->gpax : null;
                    $rawGpa = $student->gpa !== null ? (float) $student->gpa : null;
                    $hasNoEvaluatedGrades = ($rawGpax === null || $rawGpax === 0.0) && $passedCredits === 0;
                    $termGpa = $hasNoEvaluatedGrades ? null : $rawGpa;
                    $gpax = $hasNoEvaluatedGrades ? null : $rawGpax;

                    $items[] = [
                        'student_id' => (int) $student->id,
                        'student_code' => (string) $student->student_code,
                        'curriculum_id' => $student->curriculum_id !== null ? (int) $student->curriculum_id : null,
                        'study_plan_id' => $student->study_plan_id !== null ? (int) $student->study_plan_id : null,
                        'system_department_id' => $student->system_department_id !== null ? (int) $student->system_department_id : null,
                        'cohort_year' => $cohortYear,
                        'teacher_id' => $student->teacher_id,
                        'admission_channel_id' => $student->admission_channel_id !== null ? (int) $student->admission_channel_id : null,
                        'student_status_name' => $student->studentStatus?->status_name,
                        'student_sub_status_id' => $student->student_sub_status_id !== null ? (int) $student->student_sub_status_id : null,
                        'student_sub_status_name' => $student->studentSubStatus?->sub_status_name,
                        'academic_year' => $termYearCe,
                        'academic_year_be' => $termYearBe,
                        'semester' => $studySemester,
                        'term_order' => ($termYearBe * 10) + $studySemester,
                        'study_year_level' => $studyYear,
                        'study_term' => $studySemester,
                        'is_latest_term' => true,
                        'plan_status' => 'n_a',
                        'grade_tier' => $this->gradeTier($gpax),
                        'term_gpa' => $termGpa,
                        'gpax_cumulative' => $gpax,
                        'term_credits' => 0,
                        'cumulative_credits' => $passedCredits,
                        'has_grade_history' => false,
                        'student_updated_at' => $student->updated_at?->toIso8601String(),
                        'student_deleted_at' => $student->deleted_at?->toIso8601String(),
                    ];
                }

                continue;
            }

            $planRows = $this->planRowsForStudent($student);
            $creditUnitByCode = $this->creditUnitMap($planRows ?? []);

            $grouped = [];

            foreach ($attempts as $attempt) {
                $yearCe = (int) ($attempt['academic_year'] ?? 0);
                $sem = (int) ($attempt['semester_order'] ?? 0);
                $grouped["{$yearCe}-{$sem}"][] = $attempt;
            }

            uksort($grouped, function (string $left, string $right): int {
                [$ly, $ls] = array_map('intval', explode('-', $left));
                [$ry, $rs] = array_map('intval', explode('-', $right));

                return [$ly, $ls] <=> [$ry, $rs];
            });

            $cumulativeAttempts = [];
            $cumulativePassedCredits = 0.0;
            $lastTermKey = array_key_last($grouped);

            foreach ($grouped as $termKey => $termAttempts) {
                array_push($cumulativeAttempts, ...$termAttempts);
                $first = $termAttempts[0];
                $yearCe = (int) $first['academic_year'];
                $yearBe = $yearCe + 543;
                $semester = (int) $first['semester_order'];
                $studyYearLevel = isset($first['study_year']) && is_numeric($first['study_year'])
                    ? (int) $first['study_year']
                    : ($entryYearCe !== null ? max(1, $yearCe - $entryYearCe + 1) : 1);

                $termCredits = array_sum(array_map(
                    function (array $attempt) use ($creditUnitByCode): float {
                        $code = GradeValues::normalizeCode($attempt['course_code'] ?? '');
                        $gradeLetter = strtoupper(trim((string) ($attempt['grade_letter'] ?? '')));

                        return ($attempt['enrollment_type'] ?? 'credit') === 'credit'
                            && ($creditUnitByCode[$code] ?? 'credits') !== 'hours'
                            && in_array($gradeLetter, GradeValues::PASS_GRADES, true)
                                ? (float) ($attempt['credit'] ?? 0)
                                : 0.0;
                    },
                    $termAttempts,
                ));
                $cumulativePassedCredits += $termCredits;

                $termGpa = $this->nullableGpa($termAttempts);
                $gpaxCumulative = $this->nullableGpa($cumulativeAttempts);
                $planStatus = $this->termPlanStatus($planRows, $cumulativeAttempts, $studyYearLevel, $semester);

                $items[] = [
                    'student_id' => (int) $student->id,
                    'student_code' => (string) $student->student_code,
                    'curriculum_id' => $student->curriculum_id !== null ? (int) $student->curriculum_id : null,
                    'study_plan_id' => $student->study_plan_id !== null ? (int) $student->study_plan_id : null,
                    'system_department_id' => $student->system_department_id !== null ? (int) $student->system_department_id : null,
                    'cohort_year' => $cohortYear,
                    'teacher_id' => $student->teacher_id,
                    'admission_channel_id' => $student->admission_channel_id !== null ? (int) $student->admission_channel_id : null,
                    'student_status_name' => $student->studentStatus?->status_name,
                    'student_sub_status_id' => $student->student_sub_status_id !== null ? (int) $student->student_sub_status_id : null,
                    'student_sub_status_name' => $student->studentSubStatus?->sub_status_name,
                    'academic_year' => $yearCe,
                    'academic_year_be' => $yearBe,
                    'semester' => $semester,
                    'term_order' => ($yearBe * 10) + $semester,
                    'study_year_level' => $studyYearLevel,
                    'study_term' => $semester,
                    'is_latest_term' => $termKey === $lastTermKey,
                    'plan_status' => $planStatus,
                    'grade_tier' => $this->gradeTier($gpaxCumulative),
                    'term_gpa' => $termGpa,
                    'gpax_cumulative' => $gpaxCumulative,
                    'term_credits' => GradeValues::number($termCredits),
                    'cumulative_credits' => GradeValues::number($cumulativePassedCredits),
                    'has_grade_history' => true,
                    'student_updated_at' => $student->updated_at?->toIso8601String(),
                    'student_deleted_at' => $student->deleted_at?->toIso8601String(),
                ];
            }
        }

        return [
            'items' => $items,
            'meta' => [
                ...$batch['meta'],
                'item_count' => count($items),
            ],
        ];
    }

    public function studentPlanFulfillments(
        int $afterId,
        int $perPage,
        ?string $updatedSince,
        bool $includeDeleted,
    ): array {
        $batch = $this->fetchStudentBatch($afterId, $perPage, $updatedSince, $includeDeleted);
        $items = [];

        foreach ($batch['students'] as $student) {
            $planRows = $this->planRowsForStudent($student);

            if ($planRows === null) {
                continue;
            }

            $attempts = $this->sortedAttempts((int) $student->id);
            $duePeriod = $this->latestPeriodForStudent($student, $attempts);

            if ($duePeriod === null) {
                continue;
            }

            $entryYearCe = $this->studyYears->studentEntryYear($student->entry_year, (string) $student->student_code);
            $cohortYear = $this->cohortYear((string) $student->student_code);
            [$allocatedSlots, $assigned] = $this->allocateAttempts($planRows, $attempts);

            foreach ($allocatedSlots as $slot) {
                $plannedYear = isset($slot['plan_study_year']) && is_numeric($slot['plan_study_year'])
                    ? (int) $slot['plan_study_year']
                    : null;
                $plannedSemester = isset($slot['plan_semester_order']) && is_numeric($slot['plan_semester_order'])
                    ? (int) $slot['plan_semester_order']
                    : null;

                if ($plannedYear === null || $plannedSemester === null) {
                    continue;
                }

                $slotType = (string) $slot['_slot_type'];
                $slotAttempts = [];

                foreach ($slot['_assigned_codes'] ?? [] as $assignedCode) {
                    if (isset($assigned[$assignedCode]['aggregate']['attempts'])) {
                        array_push($slotAttempts, ...$assigned[$assignedCode]['aggregate']['attempts']);
                    }
                }

                usort(
                    $slotAttempts,
                    fn (array $left, array $right): int => GradeValues::attemptOrder($left) <=> GradeValues::attemptOrder($right),
                );

                $attemptCount = count($slotAttempts);

                if ($slotType === DwPlanSlotHelper::SLOT_HOURS) {
                    if ($attemptCount === 0) {
                        continue;
                    }
                } elseif ([$plannedYear, $plannedSemester] > $duePeriod) {
                    continue;
                }

                $requiredCredit = is_numeric($slot['credit'] ?? null) ? (float) $slot['credit'] : 0.0;
                $completedCredit = min($requiredCredit, (float) ($slot['_completed_credit'] ?? 0.0));
                $remainingCredit = max(0.0, $requiredCredit - $completedCredit);

                $creditRegistered = array_sum(array_map(
                    fn (array $attempt): float => is_numeric($attempt['credit'] ?? null)
                        ? (float) $attempt['credit']
                        : 0.0,
                    $slotAttempts,
                ));

                $weightedGradePoint = $attemptCount > 0 ? $this->nullableGpa($slotAttempts) : null;
                $latestAttempt = $attemptCount > 0 ? $slotAttempts[$attemptCount - 1] : null;
                $matchedCodes = array_values(array_unique(array_map('strval', $slot['_assigned_codes'] ?? [])));
                $matchedCodesCsv = $matchedCodes === [] ? null : substr(implode(',', $matchedCodes), 0, 255);
                $isFulfilled = $requiredCredit > 0
                    ? ($completedCredit + 0.0001 >= $requiredCredit)
                    : $this->hasPassedCreditAttempt($slotAttempts);

                $status = match (true) {
                    $attemptCount === 0 => 'not_registered',
                    $isFulfilled => 'passed',
                    $completedCredit > 0.0001 => 'partial',
                    default => 'failed_or_w',
                };

                $plannedAcademicYearCe = $entryYearCe !== null
                    ? $entryYearCe + max(1, $plannedYear) - 1
                    : (isset($slot['plan_year_be']) && is_numeric($slot['plan_year_be'])
                        ? ((int) $slot['plan_year_be'] - 543)
                        : null);
                $plannedAcademicYearBe = $plannedAcademicYearCe !== null ? $plannedAcademicYearCe + 543 : null;
                $plannedTermOrder = $plannedAcademicYearBe !== null
                    ? ($plannedAcademicYearBe * 10) + $plannedSemester
                    : null;

                $items[] = [
                    'student_id' => (int) $student->id,
                    'student_code' => (string) $student->student_code,
                    'curriculum_id' => $student->curriculum_id !== null ? (int) $student->curriculum_id : null,
                    'study_plan_id' => $student->study_plan_id !== null ? (int) $student->study_plan_id : null,
                    'cohort_year' => $cohortYear,
                    'source_slot_key' => (string) $slot['_source_slot_key'],
                    'source_slot_id' => $slot['_source_slot_id'],
                    'slot_type' => $slotType,
                    'slot_code' => (string) $slot['_slot_code'],
                    'slot_name_th' => (string) ($slot['course_name'] ?? $slot['_slot_code']),
                    'subject_code' => $slot['_subject_code'],
                    'course_category' => $slot['course_category'] ?? null,
                    'course_sub_category' => $slot['course_sub_category'] ?? null,
                    'course_group' => $slot['course_group'] ?? ($slot['course_sub_category'] ?? ($slot['course_category'] ?? null)),
                    'planned_year' => $plannedYear,
                    'planned_semester' => $plannedSemester,
                    'planned_academic_year' => $plannedAcademicYearCe,
                    'planned_academic_year_be' => $plannedAcademicYearBe,
                    'planned_term_order' => $plannedTermOrder,
                    'required_credit' => GradeValues::number($requiredCredit),
                    'completed_credit' => GradeValues::number($completedCredit),
                    'remaining_credit' => GradeValues::number($remainingCredit),
                    'credit_unit' => $slot['credit_unit'] ?? 'credits',
                    'latest_grade_letter' => $latestAttempt !== null ? (string) ($latestAttempt['grade_letter'] ?? 'NONE') : 'NONE',
                    'credit_registered' => GradeValues::number($creditRegistered),
                    'weighted_grade_point' => $weightedGradePoint,
                    'attempt_count' => $attemptCount,
                    'matched_course_count' => count($matchedCodes),
                    'matched_course_codes' => $matchedCodesCsv,
                    'plan_course_status' => $status,
                    'is_on_plan' => $status === 'passed',
                    'student_updated_at' => $student->updated_at?->toIso8601String(),
                    'student_deleted_at' => $student->deleted_at?->toIso8601String(),
                ];
            }
        }

        return [
            'items' => $items,
            'meta' => [
                ...$batch['meta'],
                'item_count' => count($items),
            ],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $with
     * @return array{students: Collection<int, Student>, meta: array<string, mixed>}
     */
    private function fetchStudentBatch(
        int $afterId,
        int $perPage,
        ?string $updatedSince,
        bool $includeDeleted,
        array $with = [],
    ): array {
        $query = $includeDeleted ? Student::withTrashed() : Student::query();

        if ($with !== []) {
            $query->with($with);
        }

        if ($afterId > 0) {
            $query->where('id', '>', $afterId);
        }

        if ($updatedSince !== null) {
            $since = CarbonImmutable::parse($updatedSince)->setTimezone(config('app.timezone'));

            $query->where(function (Builder $builder) use ($since, $includeDeleted): void {
                $builder->where('updated_at', '>=', $since);

                if ($includeDeleted) {
                    $builder->orWhere('deleted_at', '>=', $since);
                }
            });
        }

        $rows = $query
            ->orderBy('id')
            ->limit($perPage + 1)
            ->get();

        $hasMore = $rows->count() > $perPage;
        $students = $hasMore ? $rows->slice(0, $perPage)->values() : $rows->values();
        $lastStudent = $students->last();

        return [
            'students' => $students,
            'meta' => [
                'after_id' => $afterId,
                'per_page' => $perPage,
                'batch_student_count' => $students->count(),
                'next_cursor' => $hasMore && $lastStudent !== null ? (int) $lastStudent->id : null,
                'has_more' => $hasMore,
                'updated_since' => $updatedSince,
                'include_deleted' => $includeDeleted,
                'exported_at' => now()->toIso8601String(),
            ],
        ];
    }

    private function sortedAttempts(int $studentId): array
    {
        try {
            $attempts = $this->attemptStore->attempts($studentId) ?? [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }

        usort($attempts, fn (array $left, array $right): int => GradeValues::attemptOrder($left) <=> GradeValues::attemptOrder($right));

        return $attempts;
    }

    private function planRowsForStudent(Student $student): ?array
    {
        $studyPlanId = (int) ($student->study_plan_id ?? 0);

        if ($studyPlanId < 1) {
            return null;
        }

        if (array_key_exists($studyPlanId, $this->planRowsCache)) {
            return $this->planRowsCache[$studyPlanId];
        }

        try {
            $payload = $this->studyPlans->getCourses($studyPlanId);

            if (! is_array($payload)) {
                return $this->planRowsCache[$studyPlanId] = null;
            }

            [$planRows] = $this->studyPlanPayload->coursesAndTotalCredits($payload, $studyPlanId);
            $hourNodeIds = $this->studyPlans->hourRequirementNodeIds($studyPlanId);

            return $this->planRowsCache[$studyPlanId] = DwPlanSlotHelper::annotateSlots(
                $studyPlanId,
                PlanSlots::withCreditUnits($planRows, $hourNodeIds),
            );
        } catch (Throwable) {
            return $this->planRowsCache[$studyPlanId] = null;
        }
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: array<string, array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function allocateAttempts(array $annotatedPlanRows, array $attempts): array
    {
        $normalizedAttempts = array_map(function (array $attempt) use ($annotatedPlanRows): array {
            $credit = $attempt['credit'] ?? null;

            if (! is_numeric($credit)) {
                $enriched = PlanSlots::withPlanCredits([$attempt], $annotatedPlanRows, true)[0];
                $credit = is_numeric($enriched['credit'] ?? null) ? (float) $enriched['credit'] : 0.0;
                $attempt['_is_in_plan'] = $attempt['_is_in_plan'] ?? ($enriched['_is_in_plan'] ?? true);
            } else {
                $credit = (float) $credit;
            }

            return [
                ...$attempt,
                'course_code' => GradeValues::normalizeCode($attempt['course_code'] ?? ''),
                'enrollment_type' => $attempt['enrollment_type'] ?? 'credit',
                'grade_letter' => strtoupper(trim((string) ($attempt['grade_letter'] ?? ''))),
                'credit' => $credit,
            ];
        }, $attempts);

        $ordered = DwPlanSlotHelper::sortSlotsForAllocation($annotatedPlanRows);
        $slots = PlanSlots::fromPlanRows($ordered);
        $aggregates = $this->allocator->aggregate($normalizedAttempts);
        [$slots, $assigned, $over] = $this->allocator->allocate($slots, $aggregates);

        // Additional free-elective pass for CMIS category FREE slots (e.g. KPS-FREE-ELECTIVE-NONGE-2569)
        // that are not literally coded as "FREE".
        usort(
            $over,
            fn (array $left, array $right): int => GradeValues::attemptOrder($left['aggregate']['latest'])
                <=> GradeValues::attemptOrder($right['aggregate']['latest']),
        );

        $remainingOver = [];

        foreach ($over as $item) {
            $aggregate = $item['aggregate'];
            $courseCode = (string) $aggregate['course_code'];
            $courseCredit = (float) ($aggregate['credit'] ?? 0);
            $placed = false;

            if (GradeValues::completesCredit($aggregate) && $courseCredit > 0) {
                foreach ($slots as $slotIndex => $slot) {
                    if (($slot['_slot_type'] ?? null) !== DwPlanSlotHelper::SLOT_FREE_ELECTIVE) {
                        continue;
                    }

                    $allocationRemaining = PlanSlots::allocationRemaining($slot);

                    if ($allocationRemaining <= 0 || $courseCredit > $allocationRemaining) {
                        continue;
                    }

                    $slots[$slotIndex]['_assigned_codes'][] = $courseCode;
                    $slots[$slotIndex]['_allocated_credit'] += min($courseCredit, $allocationRemaining);
                    $slots[$slotIndex]['_completed_credit'] += min(
                        $courseCredit,
                        PlanSlots::remaining($slots[$slotIndex]),
                    );
                    $assigned[$courseCode] = [
                        'aggregate' => $aggregate,
                        'slot' => $slots[$slotIndex],
                        'slot_index' => $slotIndex,
                    ];
                    $placed = true;
                    break;
                }
            }

            if (! $placed) {
                $remainingOver[] = $item;
            }
        }

        return [$slots, $assigned, $remainingOver];
    }

    private function creditUnitMap(array $planRows): array
    {
        $map = [];

        foreach ($planRows as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $unit = $slot['credit_unit'] ?? 'credits';
            $code = GradeValues::normalizeCode($slot['course_code'] ?? '');

            if ($code !== '') {
                $map[$code] = $unit;
            }

            foreach (($slot['courses'] ?? []) as $course) {
                if (is_array($course)) {
                    $nestedCode = GradeValues::normalizeCode($course['course_code'] ?? '');

                    if ($nestedCode !== '') {
                        $map[$nestedCode] = $unit;
                    }
                }
            }
        }

        return $map;
    }

    private function nullableGpa(array $attempts): ?float
    {
        $points = 0.0;
        $credits = 0.0;

        foreach ($attempts as $attempt) {
            if (($attempt['enrollment_type'] ?? 'credit') !== 'credit' || $attempt['grade_point'] === null) {
                continue;
            }

            $credit = (float) ($attempt['credit'] ?? 0);
            $points += ((float) $attempt['grade_point']) * $credit;
            $credits += $credit;
        }

        return $credits > 0 ? round($points / $credits, 2) : null;
    }

    private function gradeTier(?float $gpax): string
    {
        if ($gpax === null) {
            return 'unknown';
        }

        return match (true) {
            $gpax >= 3.25 => 'honors',
            $gpax >= 2.00 => 'normal',
            $gpax >= 1.75 => 'warning',
            default => 'critical',
        };
    }

    private function termPlanStatus(
        ?array $planRows,
        array $cumulativeAttempts,
        int $studyYearLevel,
        int $semester,
    ): string {
        if ($planRows === null || $planRows === []) {
            return 'n_a';
        }

        $hasCreditSlots = false;

        foreach ($planRows as $slot) {
            if (($slot['_slot_type'] ?? null) !== DwPlanSlotHelper::SLOT_HOURS) {
                $hasCreditSlots = true;
                break;
            }
        }

        if (! $hasCreditSlots) {
            return 'n_a';
        }

        [$allocatedSlots] = $this->allocateAttempts($planRows, $cumulativeAttempts);

        $dueSlots = array_filter(
            $allocatedSlots,
            fn (array $slot): bool => ($slot['_slot_type'] ?? null) !== DwPlanSlotHelper::SLOT_HOURS
                && isset($slot['plan_study_year'], $slot['plan_semester_order'])
                && [(int) $slot['plan_study_year'], (int) $slot['plan_semester_order']] <= [$studyYearLevel, $semester],
        );

        if ($dueSlots === []) {
            return 'on_plan';
        }

        foreach ($dueSlots as $slot) {
            if (PlanSlots::remaining($slot) > 0.0001) {
                return 'off_plan';
            }
        }

        return 'on_plan';
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function latestPeriodForStudent(Student $student, array $attempts): ?array
    {
        if ($attempts !== []) {
            $latest = $attempts[array_key_last($attempts)];

            if (isset($latest['study_year'], $latest['semester_order'])) {
                return [(int) $latest['study_year'], (int) $latest['semester_order']];
            }
        }

        if ($student->study_year !== null && $student->study_semester !== null) {
            return [(int) $student->study_year, (int) $student->study_semester];
        }

        return null;
    }

    private function hasPassedCreditAttempt(array $attempts): bool
    {
        foreach ($attempts as $attempt) {
            $gradeLetter = strtoupper(trim((string) ($attempt['grade_letter'] ?? '')));

            if (($attempt['enrollment_type'] ?? 'credit') === 'credit'
                && in_array($gradeLetter, GradeValues::PASS_GRADES, true)) {
                return true;
            }
        }

        return false;
    }

    private function cohortYear(string $studentCode): ?int
    {
        return preg_match('/^(\d{2})/', trim($studentCode), $matches) === 1
            ? (int) $matches[1]
            : null;
    }
}
