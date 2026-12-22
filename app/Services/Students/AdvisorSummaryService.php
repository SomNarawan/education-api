<?php

namespace App\Services\Students;

use App\Constants\Status;
use App\Constants\StudySemester;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Counts of the students of one advisor for the advisor overview page: by
 * status, by GPAX range (students who are still studying or have graduated),
 * by study year, by plan status and by entry year.
 *
 * Plan status of a studying student comes from the grade import, which already
 * compares the grades with the study plan: data/enrollments_not_pass/{id}.json
 * lists the courses of the plan that are due (up to the latest imported term)
 * but not passed or not taken. A non-empty list = off plan, an empty list = on
 * plan, no file = unknown (grades were never imported).
 *
 * Blocks that cannot be computed yet are listed in `blocks` with a reason, so
 * the page can show them as "waiting" instead of inventing numbers.
 */
class AdvisorSummaryService
{
    public const PLAN_ON = 'on_plan';

    public const PLAN_OFF = 'off_plan';

    public const PLAN_UNKNOWN = 'unknown';

    private const FOLLOW_UP_GPAX = 2.00;

    public function __construct(
        private readonly LocalJsonFileStore $jsonFiles,
        private readonly AdvisorHistoryService $history,
    ) {}

    public const RANGE_HIGH = 'range_3_25_4_00';

    public const RANGE_GOOD = 'range_2_00_3_24';

    public const RANGE_WARNING = 'range_1_75_1_99';

    public const RANGE_RISK = 'range_0_00_1_74';

    public const NO_GPAX = 'no_gpax';

    /**
     * @return list<array{teacher_id: string, teacher_full_name: string|null, student_count: int}>
     */
    public function advisors(?int $departmentId = null): array
    {
        return DB::table('students')
            ->whereNull('deleted_at')
            ->when($departmentId !== null, fn ($query) => $query->where('system_department_id', $departmentId))
            ->whereNotNull('teacher_id')
            ->where('teacher_id', '<>', '')
            ->groupBy('teacher_id')
            ->selectRaw('teacher_id, MAX(teacher_full_name) AS teacher_full_name, COUNT(*) AS student_count')
            ->orderBy('teacher_full_name')
            ->orderBy('teacher_id')
            ->get()
            ->map(fn (object $row): array => [
                'teacher_id' => (string) $row->teacher_id,
                'teacher_full_name' => $row->teacher_full_name,
                'student_count' => (int) $row->student_count,
            ])
            ->all();
    }

    protected function teacherName(string $teacherId, ?int $departmentId): ?string
    {
        return DB::table('students')->where('teacher_id', $teacherId)
            ->when($departmentId !== null, fn ($query) => $query->where('system_department_id', $departmentId))
            ->value('teacher_full_name');
    }

    /**
     * The non-deleted students of an advisor, with the columns the overview and
     * the history need.
     */
    public function studentRows(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null, bool $history = false): Collection
    {
        $rows = $teacherId === null && $departmentId === null
            ? collect()
            : DB::table('students')
                ->join('student_statuses', 'student_statuses.id', '=', 'students.student_status_id')
                ->leftJoin('titles', 'titles.id', '=', 'students.title_id')
                ->when($departmentId !== null, fn ($query) => $query->leftJoin('admission_channels', 'admission_channels.id', '=', 'students.admission_channel_id'))
                ->whereNull('students.deleted_at')
                ->when($departmentId !== null, fn ($query) => $query->where('students.system_department_id', $departmentId))
                ->when($teacherId !== null, fn ($query) => $query->where('students.teacher_id', $teacherId))
                ->when($curriculumIds !== null, fn ($query) => $query->whereIn('students.curriculum_id', $curriculumIds))
                ->get([
                    'students.id',
                    'students.student_code',
                    'students.first_name_th',
                    'students.last_name_th',
                    'titles.title_abbr_th',
                    'students.study_plan_id',
                    'students.entry_year',
                    'students.study_year',
                    'students.gpax',
                    'students.updated_at',
                    'student_statuses.status_name',
                    ...($departmentId === null ? [] : ['students.teacher_id', 'students.teacher_full_name', 'admission_channels.channel_name as admission_channel']),
                ]);

        $rows->each(function (object $row) use ($departmentId): void {
            $row->full_name_th = trim(($row->title_abbr_th ?? '').($row->first_name_th ?? '').' '.($row->last_name_th ?? ''));
            unset($row->title_abbr_th, $row->first_name_th, $row->last_name_th);
            if ($departmentId !== null) {
                $advisorId = (string) ($row->teacher_id ?? '');
                $name = trim((string) $row->teacher_full_name);
                $row->advisor_name = $advisorId === '' ? null : ($name === '' ? $advisorId : $name);
            }
        });

        return $rows;
    }

    /**
     * Everything the advisor page needs at first sight. Cheap: database rows and
     * the plan result files of the studying students only. The history of past
     * terms is served separately by AdvisorHistoryService.
     *
     * With a past term ($asOf: academic year and semester), the registry
     * snapshot determines the population and status when the source has one.
     * The legacy source falls back to students with results in that term.
     *
     * @param  list<int>|null  $curriculumIds
     * @param  array{int, int}|null  $asOf
     */
    public function overview(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null): array
    {
        $rows = $this->studentRows($teacherId, $departmentId, $curriculumIds, $asOf);
        $atTerm = null;
        $registryAtTerm = false;
        if ($asOf !== null) {
            $atTerm = collect($this->history->termStudents($rows, $asOf[0], $asOf[1], includeAdvisorTrends: $departmentId !== null && $teacherId === null))->keyBy('id');
            $registryAtTerm = $atTerm->contains(fn (array $student): bool => array_key_exists('registry_status', $student));
            if ($registryAtTerm) {
                $atTerm = $atTerm->filter(fn (array $student): bool => $student['registry_status'] !== null);
            }
            $rows = $rows->filter(fn (object $row): bool => $atTerm->has((int) $row->id))->values();
        }

        $totals = ['all' => 0, 'studying' => 0, 'graduated' => 0, 'retired' => 0, 'other' => 0];
        $studyingGpax = $this->emptyRanges();
        $graduatedGpax = $this->emptyRanges();
        $gpaxLatestResultTerm = null;
        $gpaxReferenceTerm = $asOf === null ? null : $this->termOf(...$asOf);
        $studyingByStudyYear = [];
        $planStatus = $this->emptyPlanStatus();
        $byEntryYear = [];
        $gpaxZero = 0;
        $gpaxMissing = 0;
        $gpaxIssueStudents = [];
        $offPlanStudents = [];
        $unitReviewStudents = [];
        $overDuration = 0;
        $usingImport = false;
        $advisorsByPlan = [];
        $showAdvisorBreakdown = $departmentId !== null && $teacherId === null;

        foreach ($rows as $row) {
            $then = $atTerm?->get((int) $row->id);
            if ($then !== null) {
                // The figures of that term replace today's; the row is not saved.
                $row->gpax = $then['gpax'];
                $row->study_year = $then['term_study_year'];
                if (array_key_exists('grade_tier', $then)) {
                    $row->grade_tier = $then['grade_tier'];
                    $row->is_at_risk = $then['is_at_risk'];
                }
            }
            $kind = $then !== null ? ($then['status'] ?? 'studying') : $this->statusKind((string) $row->status_name);
            $year = (int) $row->entry_year;

            $byEntryYear[$year] ??= [
                'entry_year' => $year,
                'total' => 0,
                'studying' => 0,
                'graduated' => 0,
                'retired' => 0,
                'other' => 0,
                'gpax' => $this->emptyRanges(),
                'graduated_gpax' => $this->emptyRanges(),
                'plan' => $this->emptyPlanStatus(),
                'students' => [],
            ];

            $totals['all']++;
            $totals[$kind]++;
            $byEntryYear[$year]['total']++;
            $byEntryYear[$year][$kind]++;
            $student = [
                'id' => (int) $row->id, 'student_code' => (string) $row->student_code,
                'full_name_th' => $row->full_name_th,
                'study_year' => $row->study_year === null ? null : (int) $row->study_year,
                'current_gpax' => $row->gpax === null ? null : (float) $row->gpax,
                'gpax' => $row->gpax === null ? null : (float) $row->gpax,
                'status' => $kind,
                ...($then === null ? [] : ['term_study_year' => $then['term_study_year']]),
                ...($then !== null && array_key_exists('registry_status', $then) ? ['registry_status' => $then['registry_status']] : []),
                ...($then === null && property_exists($row, 'registry_status') ? ['registry_status' => $row->registry_status] : []),
                ...(property_exists($row, 'grade_tier') ? ['grade_tier' => $row->grade_tier, 'is_at_risk' => $row->is_at_risk] : []),
                ...($departmentId === null ? [] : ['admission_channel' => $row->admission_channel]),
            ];
            $advisorId = $showAdvisorBreakdown ? (string) ($row->teacher_id ?? '') : '';
            $assessment = null;
            if ($kind === 'studying') {
                $assessment = $then !== null
                    ? ['confirmed' => $then['pending_courses'] ?? [], 'unassessed' => $then['unassessed_courses']]
                    : $this->pendingCoursesOf((int) $row->id, (string) $row->student_code, (int) $row->study_plan_id);
                $latestResultTerm = $this->history->latestTermOf((int) $row->id, $asOf);
                $gpaxLatestResultTerm = $this->laterTerm($gpaxLatestResultTerm, $latestResultTerm);
                if ($asOf === null && isset($row->latest_term)) {
                    $reference = $this->termOf($row->latest_term['academic_year'], $row->latest_term['semester_order']);
                    $gpaxReferenceTerm = $this->laterTerm($gpaxReferenceTerm, $reference);
                }
                $student = [...$student, 'plan_status' => $then['plan_status'] ?? $this->planStatusOf($assessment),
                    'latest_grade_term' => $asOf !== null ? $this->termOf(...$asOf) : $latestResultTerm,
                    'latest_result_term' => $latestResultTerm,
                    'over_duration' => $this->isOverDuration($row)];
                $overDuration += (int) $student['over_duration'];
            }
            $rosterStudent = empty($assessment['unassessed']) ? $student
                : [...$student, 'unassessed_courses' => $assessment['unassessed']];
            $byEntryYear[$year]['students'][] = $showAdvisorBreakdown && $kind === 'studying'
                ? [...$rosterStudent, 'teacher_id' => $advisorId === '' ? null : $advisorId]
                : $rosterStudent;

            if ($kind !== 'studying' && $kind !== 'graduated') {
                continue;
            }

            $range = $this->studentRange((array) $row);

            if ($row->gpax === null) {
                $gpaxMissing++;
            } elseif ((float) $row->gpax === 0.0) {
                $gpaxZero++;
            }
            if ($row->gpax === null || (float) $row->gpax === 0.0) {
                $gpaxIssueStudents[] = $departmentId === null ? $student : [...$student, 'advisor_name' => $row->advisor_name];
            }

            if ($kind === 'studying') {
                $studyingGpax[$range]++;
                $byEntryYear[$year]['gpax'][$range]++;

                if ($row->study_year !== null) {
                    $studyingByStudyYear[(int) $row->study_year] ??= 0;
                    $studyingByStudyYear[(int) $row->study_year]++;
                }

                $usingImport = $usingImport || ! empty($assessment['used_import']);
                $plan = $student['plan_status'];
                $pending = $assessment['confirmed'] ?? [];
                $followUp = $plan === self::PLAN_OFF ? $this->followUpReasons($row, $student['over_duration'], $asOf) : [];
                if (! empty($assessment['unassessed'])) {
                    $unitReviewStudents[] = $rosterStudent;
                }
                $planStatus[$plan] = ($planStatus[$plan] ?? 0) + 1;
                $byEntryYear[$year]['plan'][$plan] = ($byEntryYear[$year]['plan'][$plan] ?? 0) + 1;
                if ($showAdvisorBreakdown) {
                    $advisorsByPlan[$advisorId] ??= [
                        'teacher_id' => $advisorId === '' ? null : (string) $advisorId,
                        'teacher_full_name' => $advisorId === '' ? null : $row->teacher_full_name,
                        'studying' => 0, 'follow_up' => 0, 'plan' => $this->emptyPlanStatus(),
                    ];
                    $advisorsByPlan[$advisorId]['teacher_full_name'] ??= $advisorId === '' ? null : $row->teacher_full_name;
                    $advisorsByPlan[$advisorId]['studying']++;
                    $advisorsByPlan[$advisorId]['follow_up'] += (int) ($followUp !== []);
                    $advisorsByPlan[$advisorId]['plan'][$plan] = ($advisorsByPlan[$advisorId]['plan'][$plan] ?? 0) + 1;
                }
                if ($plan === self::PLAN_OFF) {
                    $offPlanStudents[] = [...$student,
                        'follow_up_reasons' => $followUp,
                        ...($departmentId === null ? [] : ['advisor_name' => $row->advisor_name]),
                        ...AdvisorHistoryService::pendingDetails($pending), 'unassessed_courses' => $assessment['unassessed']];
                }
            } else {
                $graduatedGpax[$range]++;
                $byEntryYear[$year]['graduated_gpax'][$range]++;
            }
        }

        ksort($byEntryYear);
        ksort($studyingByStudyYear);
        usort($offPlanStudents, fn (array $a, array $b): int => $b['pending_count'] <=> $a['pending_count'] ?: strcmp($a['student_code'], $b['student_code']));

        return [
            'teacher_id' => $teacherId,
            'teacher_full_name' => $teacherId === null ? null : $this->teacherName($teacherId, $departmentId),
            'totals' => $totals,
            'registry_at_term' => $registryAtTerm,
            'studying_gpax' => $studyingGpax,
            'graduated_gpax' => $graduatedGpax,
            'gpax_latest_result_term' => $gpaxLatestResultTerm,
            'gpax_reference_term' => $gpaxReferenceTerm,
            'studying_by_study_year' => array_map(
                fn (int $studyYear, int $count): array => ['study_year' => $studyYear, 'count' => $count],
                array_keys($studyingByStudyYear),
                array_values($studyingByStudyYear),
            ),
            'plan_status' => $planStatus,
            'off_plan_students' => $offPlanStudents,
            'over_duration_count' => $overDuration,
            'unit_review_students' => $unitReviewStudents,
            'by_entry_year' => array_values($byEntryYear),
            // GPAX of a student who is studying or has graduated that is exactly
            // 0.00 or missing usually means grades were never imported.
            'data_quality' => [
                'gpax_zero' => $gpaxZero,
                'gpax_missing' => $gpaxMissing,
                'students' => $gpaxIssueStudents,
            ],
            'blocks' => $this->pendingBlocks($planStatus, $usingImport),
            ...($showAdvisorBreakdown ? ['advisor_breakdown' => array_values($advisorsByPlan)] : []),
        ];
    }

    /**
     * @param  array<string, int>  $planStatus
     * @return array<string, array{available: bool, reason: string|null}>
     */
    private function pendingBlocks(array $planStatus, bool $usingImport): array
    {
        $planKnown = $planStatus[self::PLAN_ON] + $planStatus[self::PLAN_OFF] > 0;

        return [
            // Plan status needs the grade import of at least one studying student.
            'plan_status' => $planKnown
                ? ['available' => true, 'reason' => $usingImport ? 'imported_plan_result' : null]
                : ['available' => false, 'reason' => 'grade_import_required'],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyPlanStatus(): array
    {
        return [self::PLAN_ON => 0, self::PLAN_OFF => 0, self::PLAN_UNKNOWN => 0];
    }

    public function gpaxStudents(?string $teacherId, string $range, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null): array
    {
        if ($asOf !== null) {
            $roster = array_column($this->overview($teacherId, $departmentId, $curriculumIds, $asOf)['by_entry_year'], 'students');

            return array_values(array_filter(
                array_merge([], ...$roster),
                fn (array $student): bool => $student['status'] === 'studying' && $this->matchesGpaxRange($student, $range),
            ));
        }

        $students = [];
        foreach ($this->studentRows($teacherId, $departmentId, $curriculumIds) as $row) {
            if ($row->status_name !== Status::STUDYING || ! $this->matchesGpaxRange((array) $row, $range)) {
                continue;
            }

            $code = (string) $row->student_code;
            $pending = $this->pendingCoursesOf((int) $row->id, $code, (int) $row->study_plan_id);
            $latestResultTerm = $this->history->latestTermOf((int) $row->id);
            $students[] = [
                'id' => (int) $row->id,
                'student_code' => $code,
                'full_name_th' => $row->full_name_th,
                'study_year' => $row->study_year === null ? null : (int) $row->study_year,
                'current_gpax' => $row->gpax === null ? null : (float) $row->gpax,
                'status' => 'studying',
                ...(property_exists($row, 'registry_status') ? ['registry_status' => $row->registry_status] : []),
                'plan_status' => $this->planStatusOf($pending),
                'unassessed_courses' => $pending['unassessed'] ?? [],
                'latest_grade_term' => $latestResultTerm,
                'latest_result_term' => $latestResultTerm,
                'over_duration' => $this->isOverDuration($row),
            ];
        }

        return $students;
    }

    /**
     * The students studying now who have no result in the term, with how far
     * their grades go and what was outstanding at their latest assessment.
     * It only says what this system holds, not why a result is missing.
     */
    public function studentsWithoutResult(?string $teacherId, int $academicYear, int $semester, ?int $departmentId = null, ?array $curriculumIds = null): array
    {
        if (! AdvisorHistoryService::isRegularTerm($semester)) {
            return [];
        }

        $students = [];
        foreach ($this->studentRows($teacherId, $departmentId, $curriculumIds) as $row) {
            if (! AdvisorHistoryService::expectsResult($row, $academicYear)
                || $this->history->hasResultIn((int) $row->id, $academicYear, $semester)) {
                continue;
            }

            $assessment = $this->pendingCoursesOf((int) $row->id, (string) $row->student_code, (int) $row->study_plan_id);
            $students[] = [
                'id' => (int) $row->id,
                'student_code' => (string) $row->student_code,
                'full_name_th' => $row->full_name_th,
                'study_year' => $row->study_year === null ? null : (int) $row->study_year,
                'current_gpax' => $row->gpax === null ? null : (float) $row->gpax,
                'plan_status' => $this->planStatusOf($assessment),
                'latest_grade_term' => $this->history->latestTermOf((int) $row->id),
                'over_duration' => $this->isOverDuration($row),
                ...($departmentId === null ? [] : ['advisor_name' => $row->advisor_name]),
                ...AdvisorHistoryService::pendingDetails($assessment === null ? null : $assessment['confirmed']),
                'unassessed_courses' => $assessment['unassessed'] ?? [],
            ];
        }
        usort($students, fn (array $a, array $b): int => strcmp($a['student_code'], $b['student_code']));

        return $students;
    }

    /**
     * Why an off plan student should be contacted before the others. A GPAX of
     * 0.00 counts only when something was graded: otherwise it just means that
     * there is no result yet.
     *
     * @return list<'low_gpax'|'over_duration'>
     */
    protected function followUpReasons(object $row, bool $overDuration, ?array $asOf = null): array
    {
        $lowGpax = $row->gpax !== null && (float) $row->gpax < self::FOLLOW_UP_GPAX
            && ((float) $row->gpax > 0 || $this->history->hasGradedCredit((int) $row->id, $asOf));

        return [...($lowGpax ? ['low_gpax'] : []), ...($overDuration ? ['over_duration'] : [])];
    }

    /** @return array{academic_year: int, semester_order: int, term_label: string} */
    private function termOf(int $academicYear, int $semester): array
    {
        return ['academic_year' => $academicYear, 'semester_order' => $semester,
            'term_label' => ($academicYear + 543).' '.StudySemester::nameTh($semester)];
    }

    /** Past the last study year of the study plan. Never true when either is unknown. */
    protected function isOverDuration(object $row): bool
    {
        $planYears = $this->history->planYears((int) $row->study_plan_id, (string) $row->student_code);

        return $planYears !== null && $row->study_year !== null && (int) $row->study_year > $planYears;
    }

    protected function planStatusOf(?array $pending): string
    {
        if (! empty($pending['confirmed'])) {
            return self::PLAN_OFF;
        }

        return $pending === null || ! empty($pending['unassessed']) ? self::PLAN_UNKNOWN : self::PLAN_ON;
    }

    protected function pendingCoursesOf(int $studentId, string $studentCode, int $studyPlanId): ?array
    {
        try {
            $notPass = $this->jsonFiles->read(StudentDataPaths::enrollmentsNotPass($studentId));
        } catch (JsonException) {
            return null;
        }

        if ($notPass === null || ! array_is_list($notPass) || count(array_filter($notPass, 'is_array')) !== count($notPass)) {
            return null;
        }

        // This is the current outstanding list, not the history of failed attempts.
        $pending = array_values(array_filter($notPass, function (mixed $course): bool {
            $grades = array_map('trim', explode(',', strtoupper((string) ($course['grade_letter'] ?? ''))));

            // An audit S still leaves the plan slot without credits.
            return ($course['enrollment_type'] ?? 'credit') === 'audit'
                || ! in_array(end($grades), ['A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'P', 'S'], true);
        }));

        return $this->history->reconcileUnits($studentId, $studentCode, $pending, $studyPlanId);
    }

    /**
     * Credits still missing from the plan. Audit rows earn none, and
     * requirements counted in hours (training) are not credits.
     */
    public static function pendingCredits(array $pending): float
    {
        return array_sum(array_map(
            fn (array $course): float => AdvisorPlanUnits::normalize($course['enrollment_type'] ?? 'credit') === 'credit'
                && ($course['credit_unit'] ?? 'credits') === 'credits'
                ? (float) ($course['credit'] ?? 0)
                : 0,
            $pending,
        ));
    }

    /**
     * @return array<string, int>
     */
    protected function emptyRanges(): array
    {
        return [
            self::RANGE_HIGH => 0,
            self::RANGE_GOOD => 0,
            self::RANGE_WARNING => 0,
            self::RANGE_RISK => 0,
            self::NO_GPAX => 0,
        ];
    }

    protected function rangeOf(mixed $gpax): string
    {
        if ($gpax === null || ! is_numeric($gpax)) {
            return self::NO_GPAX;
        }

        $value = (float) $gpax;

        return match (true) {
            $value >= 3.25 => self::RANGE_HIGH,
            $value >= 2.00 => self::RANGE_GOOD,
            $value >= 1.75 => self::RANGE_WARNING,
            default => self::RANGE_RISK,
        };
    }

    protected function studentRange(array $student): string
    {
        return $this->rangeOf($student['gpax'] ?? $student['current_gpax'] ?? null);
    }

    protected function matchesGpaxRange(array $student, string $range): bool
    {
        return $this->studentRange($student) === $range;
    }

    private function laterTerm(?array $current, ?array $candidate): ?array
    {
        if ($candidate === null) {
            return $current;
        }

        return $current === null || [$candidate['academic_year'], $candidate['semester_order']] > [$current['academic_year'], $current['semester_order']]
            ? $candidate : $current;
    }

    private function statusKind(string $statusName): string
    {
        return match ($statusName) {
            Status::STUDYING => 'studying',
            Status::GRADUATED => 'graduated',
            Status::RETIRED => 'retired',
            default => 'other',
        };
    }
}
