<?php

namespace App\Services\Students\Warehouse;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorPlanUnits;
use App\Services\StudyPlans\StudentStudyPlanStore;
use App\Services\StudyPlans\StudyPlanPayload;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use JsonException;
use RuntimeException;

/**
 * The history of the dashboards, read from student_dw: the grades and the plan
 * are those of the warehouse, and so is the plan status of every term. Only the
 * CMIS subject ids, which the warehouse does not hold, come from the study plan.
 */
class WarehouseAdvisorHistoryService extends AdvisorHistoryService
{
    private array $catalogPlans = [];

    public function __construct(
        LocalJsonFileStore $files,
        private readonly StudentStudyPlanStore $warehouseStudyPlans,
        private readonly StudyPlanPayload $warehouseStudyPlanPayload,
        AdvisorPlanUnits $units,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($files, $warehouseStudyPlans, $warehouseStudyPlanPayload, $units);
    }

    public function attemptsOf(int $studentId): array
    {
        return $this->students->attempts($studentId);
    }

    protected function hasPublishedResult(array $attempt): bool
    {
        return ! in_array($attempt['grade_key'], [0, 99], true);
    }

    protected function visibleSnapshots(object $student, array $snapshots): array
    {
        return isset($student->history_scope)
            ? array_filter($snapshots, fn (array $snapshot): bool => WarehouseStudents::matchesScope($snapshot, $student->history_scope))
            : $snapshots;
    }

    protected function termSnapshots(int $studentId): ?array
    {
        return $this->students->termSnapshots($studentId);
    }

    public function planOf(int $planId, string $studentCode): ?array
    {
        $student = $this->students->findByCode($studentCode);

        return $student === null ? null : $this->withSubjectIds($this->students->plan($student->id), $planId);
    }

    /** The study years of the curriculum: the plan of the warehouse only reaches the current term. */
    public function planYears(int $planId, string $studentCode): ?int
    {
        return $this->students->findByCode($studentCode)?->duration_years;
    }

    /**
     * The plan status of the latest term of a student and the courses missing then.
     *
     * @return array{status: string, confirmed: list<array>, unassessed: array}|null null without any term
     */
    public function currentAssessment(int $studentId): ?array
    {
        $student = $this->students->find($studentId);
        $term = $student?->latest_term;
        if ($term === null) {
            return null;
        }
        $standing = $this->standing($this->attemptsOf($studentId), $this->planOf($student->study_plan_id, $student->student_code),
            $term['academic_year'], $term['semester_order'], $student->study_year ?? 1);

        return ['status' => $standing['plan_status'],
            'confirmed' => array_map(fn (array $course): array => array_diff_key($course, ['_slot' => true]), $standing['pending_courses'] ?? []),
            'unassessed' => []];
    }

    protected function standing(array $attempts, ?array $plan, int $year, int $semester, int $studyYear, bool $unitReviewsOnly = false): array
    {
        $status = $plan['statuses']["{$year}-{$semester}"] ?? 'unknown';
        $pending = [];
        $unassessed = [];
        $latest = $plan['latest_term'] ?? null;
        $isLatestTerm = $latest !== null && [$latest['academic_year'], $latest['semester_order']] === [$year, $semester];
        $curriculum = $plan['curriculum_by_term']["{$year}-{$semester}"] ?? null;
        $slots = $plan['curricula'][$curriculum] ?? $plan['data'] ?? [];

        foreach ($status === 'off_plan' ? $slots : [] as $code => $slot) {
            $due = $slot['planned_academic_year'] === null
                ? [$slot['plan_study_year'], $slot['plan_semester_order']] <= [$studyYear, $semester]
                : [$slot['planned_academic_year'], $slot['plan_semester_order']] <= [$year, $semester];
            if (! $due) {
                continue;
            }
            $unit = $slot['enrollment_type'];
            $onPlan = $isLatestTerm ? $slot['is_on_plan'] : null;
            if ($onPlan === true) {
                continue;
            }
            $letters = [];
            $reasons = [];
            $passed = false;
            $passedAmount = 0;
            $inProgress = false;
            foreach ($attempts as $attempt) {
                if ($attempt['course_code'] !== (string) $code
                    || [$attempt['academic_year'], $attempt['semester_order']] > [$year, $semester]
                    || AdvisorPlanUnits::normalize($attempt['enrollment_type'] ?? 'credit') !== $unit) {
                    continue;
                }
                $letters[] = $attempt['grade_letter'];
                if ($attempt['is_pass']) {
                    $passed = true;
                    $passedAmount += $attempt['credit'];
                } elseif ($attempt['is_withdrawn']) {
                    $reasons['withdrawn'] = true;
                } elseif ($this->hasPublishedResult($attempt)) {
                    $reasons['failed'] = true;
                } elseif ([$attempt['academic_year'], $attempt['semester_order']] === [$year, $semester]) {
                    $inProgress = true;
                }
            }
            if ($onPlan === null && ($inProgress || ($passed && ($unit !== 'hour' || ($slot['credit'] !== null && $passedAmount >= $slot['credit']))))) {
                continue;
            }
            $remaining = $slot['credit'];
            if ($unit === 'hour' && $remaining !== null) {
                $remaining = $remaining > $passedAmount ? $remaining - $passedAmount : null;
            }
            if (($isLatestTerm && $slot['plan_course_status'] === 'not_registered') || (! $isLatestTerm && $letters === [])) {
                $reasons = ['not_registered' => true];
            }
            $course = [
                '_slot' => (string) $code, 'course_code' => (string) $code, 'course_name' => $slot['course_name'],
                'study_period' => $slot['plan_study_period'], 'semester_year_be' => $slot['plan_year_be'],
                'grade_letter' => $letters === [] ? null : implode(', ', $letters),
                'enrollment_type' => $unit, 'credit' => $remaining, 'credit_unit' => $slot['credit_unit'],
                'backlog_reasons' => array_keys($reasons),
                ...array_intersect_key($slot, ['subject_id' => true, 'subject_version' => true]),
            ];
            if ($onPlan === null && $unit === 'hour' && $passed && $slot['credit'] === null) {
                $unassessed[] = $course;
            } else {
                $pending[] = $course;
            }
        }

        return ['plan_status' => $status, 'curriculum_unavailable' => false, 'pending_courses' => $pending,
            'unassessed' => $unassessed, 'unit_reviews' => []];
    }

    protected function withCurrentStatus(?array $pending, string $key, array $standings, array $periods, array $attempts = [], ?array $plan = null): ?array
    {
        if ($pending === null) {
            return null;
        }
        $last = array_key_last($periods);
        $lastPeriod = [$periods[$last]['year'], $periods[$last]['semester']];
        $selectedPeriod = array_map('intval', explode('-', $key));
        $curriculum = $plan['curriculum_by_term'][$key] ?? null;
        $slots = $plan['curricula'][$curriculum] ?? $plan['data'] ?? [];

        return array_map(function (array $course) use ($key, $last, $lastPeriod, $selectedPeriod, $attempts, $slots, $plan, $curriculum): array {
            $code = $course['_slot'];
            unset($course['_slot']);
            $slot = $slots[$code] ?? null;
            $passedAmount = 0;
            $resolved = false;
            $label = null;
            foreach ($attempts as $attempt) {
                $period = [$attempt['academic_year'], $attempt['semester_order']];
                if ($period > $lastPeriod || $attempt['course_code'] !== $code || ! $attempt['is_pass']
                    || $attempt['enrollment_type'] !== $course['enrollment_type']) {
                    continue;
                }
                $passedAmount += $attempt['credit'];
                $passed = $course['credit_unit'] === 'credits' || (isset($slot['credit']) && $passedAmount >= $slot['credit']);
                if ($passed && $period > $selectedPeriod) {
                    $resolved = true;
                    $label = ($period[0] + 543).' '.$attempt['semester_name'];
                    break;
                }
            }
            $latest = $plan['latest_term'] ?? null;
            if ($last !== $key && $latest !== null && [$latest['academic_year'], $latest['semester_order']] === $lastPeriod
                && $curriculum === ($plan['current_curriculum'] ?? null) && isset($slot['plan_course_status'])) {
                $resolved = $slot['plan_course_status'] === 'passed';
                if (! $resolved) {
                    $label = null;
                }
            } elseif (! $resolved && $course['credit_unit'] === 'hours' && ! isset($slot['credit']) && $last !== $key) {
                $resolved = null;
            }

            return [...$course, 'resolved' => $resolved, 'resolved_term_label' => $label];
        }, $pending);
    }

    /** The prerequisite column asks CMIS by subject id, which only the study plan of the curriculum has. */
    private function withSubjectIds(?array $plan, int $planId): ?array
    {
        if ($plan === null) {
            return $plan;
        }

        foreach ($plan['curricula'] as $curriculumId => $slots) {
            $sourceIds = $this->students->sourcePlanIds($curriculumId);
            if (in_array($planId, $sourceIds, true)) {
                $sourceIds = [$planId];
            }
            $catalogs = collect($sourceIds)->map(fn (int $id): array => $this->catalogPlan($id));
            if ($catalogs->contains([])) {
                continue;
            }
            $catalog = $catalogs->collapse()->groupBy('course_code');
            foreach ($slots as $code => $slot) {
                $matches = $catalog->get($code, collect());
                $scheduled = $matches->filter(fn (array $candidate): bool => (int) ($candidate['plan_study_year'] ?? 0) === $slot['plan_study_year']
                    && (int) ($candidate['plan_semester_order'] ?? 0) === $slot['plan_semester_order']);
                if ($matches->isEmpty()) {
                    continue;
                }
                $matches = $scheduled->isNotEmpty() ? $scheduled : $matches;
                $subjects = $matches->filter(fn (array $candidate): bool => (int) ($candidate['subject_id'] ?? 0) > 0)
                    ->unique(fn (array $candidate): string => $candidate['subject_id'].'-'.($candidate['subject_version'] ?? ''));
                if ($subjects->count() === 1) {
                    $subject = $subjects->first();
                    $plan['curricula'][$curriculumId][$code]['subject_id'] = (int) $subject['subject_id'];
                    $plan['curricula'][$curriculumId][$code]['subject_version'] = $subject['subject_version'] ?? null;
                }
                if ($slot['credit_unit'] === 'hours' && $matches->every(fn (array $candidate): bool => ($candidate['credit_unit'] ?? null) === 'hours' && is_numeric($candidate['credit'] ?? null))) {
                    $amounts = $matches->pluck('credit')->unique();
                    if ($amounts->count() === 1) {
                        $plan['curricula'][$curriculumId][$code]['credit'] = (int) $amounts->first();
                    }
                }
            }
        }

        $plan['data'] = $plan['curricula'][$plan['current_curriculum']] ?? [];
        return $plan;
    }

    private function catalogPlan(int $id): array
    {
        if (! array_key_exists($id, $this->catalogPlans)) {
            $this->catalogPlans[$id] = [];
            try {
                $payload = $this->warehouseStudyPlans->getCourses($id) ?? $this->warehouseStudyPlans->courses($id);
                $plan = $this->warehouseStudyPlanPayload->selected($payload, $id);
                if ((int) ($plan['curriculum_plan_id'] ?? 0) !== $id) {
                    return [];
                }
                $hours = $this->warehouseStudyPlans->hourRequirementNodeIds($id);
                if ($hours === []) {
                    try {
                        $this->warehouseStudyPlans->categories($id);
                        $hours = $this->warehouseStudyPlans->hourRequirementNodeIds($id);
                    } catch (RuntimeException $exception) {
                        report($exception);
                    }
                }
                $this->catalogPlans[$id] = array_map(fn (array $slot): array => [...$slot,
                    'credit_unit' => in_array((int) ($slot['curriculum_structure_node_id'] ?? 0), $hours, true) ? 'hours' : 'credits',
                ], array_filter($plan['data'] ?? [], 'is_array'));
            } catch (RuntimeException|JsonException|LockTimeoutException $exception) {
                report($exception);
            }
        }

        return $this->catalogPlans[$id];
    }

    protected function cacheKey(Collection $students, bool $includeAdvisorTrends): string
    {
        return 'warehouse:v1.2.3:'.config('database.connections.advisor_dw.database').':'.parent::cacheKey($students, $includeAdvisorTrends);
    }
}
