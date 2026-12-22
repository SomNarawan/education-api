<?php

namespace App\Services\Students\Warehouse;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Students\AdvisorSummaryService;
use Illuminate\Support\Collection;

/** The counts of the dashboards, for the students of student_dw. */
class WarehouseAdvisorSummaryService extends AdvisorSummaryService
{
    public function __construct(
        LocalJsonFileStore $jsonFiles,
        private readonly WarehouseAdvisorHistoryService $warehouseHistory,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($jsonFiles, $warehouseHistory);
    }

    public function advisors(?int $departmentId = null): array
    {
        return $this->students->advisors($departmentId);
    }

    public function studentRows(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null, bool $history = false): Collection
    {
        return $this->students->rows($teacherId, $departmentId, $curriculumIds, $asOf, $history);
    }

    public function overview(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null): array
    {
        $summary = [...parent::overview($teacherId, $departmentId, $curriculumIds, $asOf), 'snapshot_grade_tiers' => false];
        if ($asOf === null) {
            return $summary;
        }

        // An alumnus may no longer have a snapshot in the selected semester.
        // The graduate GPAX chart uses each student's last registry snapshot through it.
        $cohorts = [];
        $total = 0;
        foreach ($this->studentRows($teacherId, $departmentId, $curriculumIds, $asOf, true) as $student) {
            $latest = null;
            foreach ($this->students->termSnapshots($student->id) as $snapshot) {
                $period = [$snapshot['year'], $snapshot['semester']];
                if ($period <= $asOf && ($latest === null || $period > [$latest['year'], $latest['semester']])) {
                    $latest = $snapshot;
                }
            }
            if (($latest['registry_status'] ?? null) !== 'graduated' || ! WarehouseStudents::matchesScope($latest, $student->history_scope)) {
                continue;
            }

            $year = $student->entry_year;
            $cohorts[$year] ??= ['entry_year' => $year, 'graduated_gpax' => $this->emptyRanges()];
            $cohorts[$year]['graduated_gpax'][$this->studentRange($latest)]++;
            $total++;
        }
        ksort($cohorts);

        return [...$summary, 'graduated_gpax_through_term' => ['total' => $total, 'by_entry_year' => array_values($cohorts)]];
    }

    public function studentsWithoutResult(?string $teacherId, int $academicYear, int $semester, ?int $departmentId = null, ?array $curriculumIds = null): array
    {
        $rows = $this->studentRows($teacherId, $departmentId, $curriculumIds, [$academicYear, $semester])->keyBy('id');
        $termStudents = $this->warehouseHistory->termStudents($rows->values(), $academicYear, $semester, includeAdvisorTrends: $departmentId !== null && $teacherId === null);
        $students = [];
        foreach ($termStudents as $student) {
            if ($student['registry_status'] !== 'enrolled' || $student['has_result']) {
                continue;
            }

            $row = $rows->get($student['id']);
            $studyYear = $student['term_study_year'];
            $duration = $row?->duration_years;
            $students[] = [...WarehouseAdvisorHistoryService::pendingDetails($student['plan_status'] === 'on_plan' ? [] : null),
                ...$student, 'study_year' => $studyYear,
                'current_gpax' => $student['gpax'],
                'over_duration' => $duration !== null && $studyYear !== null && $studyYear > $duration,
                'latest_grade_term' => $this->warehouseHistory->latestTermOf($student['id'], [$academicYear, $semester]),
                ...($departmentId === null ? [] : ['advisor_name' => $row?->advisor_name]),
            ];
        }

        return $students;
    }

    protected function teacherName(string $teacherId, ?int $departmentId): ?string
    {
        return $this->students->teacherName($teacherId);
    }

    protected function pendingCoursesOf(int $studentId, string $studentCode, int $studyPlanId): ?array
    {
        return $this->warehouseHistory->currentAssessment($studentId);
    }

    protected function planStatusOf(?array $pending): string
    {
        return in_array($pending['status'] ?? null, [self::PLAN_ON, self::PLAN_OFF], true) ? $pending['status'] : self::PLAN_UNKNOWN;
    }

    protected function matchesGpaxRange(array $student, string $range): bool
    {
        // Legacy grade-tier lookups remain valid for older callers.
        if (in_array($range, ['honors', 'normal', 'warning', 'critical', 'unknown'], true)) {
            return ($student['grade_tier'] ?? 'unknown') === $range;
        }

        return parent::matchesGpaxRange($student, $range);
    }

    protected function followUpReasons(object $row, bool $overDuration, ?array $asOf = null): array
    {
        return [...($row->is_at_risk ? ['at_risk'] : []), ...($overDuration ? ['over_duration'] : [])];
    }

    protected function isOverDuration(object $row): bool
    {
        return $row->duration_years !== null && $row->study_year !== null && $row->study_year > $row->duration_years;
    }
}
