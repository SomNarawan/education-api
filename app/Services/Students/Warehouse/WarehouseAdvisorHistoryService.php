<?php

namespace App\Services\Students\Warehouse;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorPlanUnits;
use App\Services\StudyPlans\StudentStudyPlanStore;
use App\Services\StudyPlans\StudyPlanPayload;
use Illuminate\Support\Collection;

/**
 * The history of the dashboards, read from student_dw: the grades and the plan
 * are those of the warehouse, and so is the plan status of every term. Only the
 * CMIS subject ids, which the warehouse does not hold, come from the study plan.
 */
class WarehouseAdvisorHistoryService extends AdvisorHistoryService
{
    public function __construct(
        LocalJsonFileStore $files,
        StudentStudyPlanStore $studyPlans,
        StudyPlanPayload $studyPlanPayload,
        AdvisorPlanUnits $units,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($files, $studyPlans, $studyPlanPayload, $units);
    }

    public function attemptsOf(int $studentId): array
    {
        return $this->students->attempts($studentId);
    }

    public function planOf(int $planId, string $studentCode): ?array
    {
        $student = $this->students->findByCode($studentCode);

        return $student === null ? null : $this->withSubjectIds($this->students->plan($student->id), $planId, $studentCode);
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

        foreach ($status === 'off_plan' ? $plan['data'] : [] as $code => $slot) {
            if ([$slot['plan_study_year'], $slot['plan_semester_order']] > [$studyYear, $semester]) {
                continue;
            }
            $letters = [];
            foreach ($attempts as $attempt) {
                if ($attempt['course_code'] === (string) $code && [$attempt['academic_year'], $attempt['semester_order']] <= [$year, $semester]) {
                    $letters[] = $attempt['grade_letter'];
                }
            }
            if (array_intersect($letters, ['A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'P', 'S']) !== []) {
                continue;
            }
            $pending[] = [
                '_slot' => (string) $code, 'course_code' => (string) $code, 'course_name' => $slot['course_name'],
                'study_period' => $slot['plan_study_period'], 'semester_year_be' => $slot['plan_year_be'],
                'grade_letter' => $letters === [] ? null : implode(', ', $letters),
                'enrollment_type' => 'credit', 'credit' => $slot['credit'], 'credit_unit' => 'credits',
                ...array_intersect_key($slot, ['subject_id' => true, 'subject_version' => true]),
            ];
        }

        return ['plan_status' => $status, 'curriculum_unavailable' => false, 'pending_courses' => $pending,
            'unassessed' => [], 'unit_reviews' => []];
    }

    /** The prerequisite column asks CMIS by subject id, which only the study plan of the curriculum has. */
    private function withSubjectIds(?array $plan, int $planId, string $studentCode): ?array
    {
        if ($plan === null) {
            return null;
        }
        foreach (parent::planOf($planId, $studentCode)['data'] ?? [] as $slot) {
            $code = (string) ($slot['course_code'] ?? '');
            if (isset($plan['data'][$code]) && (int) ($slot['subject_id'] ?? 0) > 0) {
                $plan['data'][$code]['subject_id'] = (int) $slot['subject_id'];
                $plan['data'][$code]['subject_version'] = $slot['subject_version'] ?? null;
            }
        }

        return $plan;
    }

    protected function cacheKey(Collection $students, bool $includeAdvisorTrends): string
    {
        return 'warehouse:'.parent::cacheKey($students, $includeAdvisorTrends);
    }
}
