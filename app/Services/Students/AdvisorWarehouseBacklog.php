<?php

namespace App\Services\Students;

use Illuminate\Support\Facades\DB;

class AdvisorWarehouseBacklog
{
    public function summarize(?string $teacherId, ?int $departmentId = null): array
    {
        $result = [
            'enrolled' => 0,
            'plan_coverage' => 0,
            'academic_year' => null,
            'students_by_plan_status' => ['on_plan' => 0, 'off_plan' => 0, 'unknown' => 0],
            'courses' => [],
        ];
        if ($teacherId === null && $departmentId === null) {
            return $result;
        }
        $db = DB::connection('advisor_dw');
        $latest = $db->table('fact_student_term_snapshot as snapshot')
            ->join('dim_academic_term as term', 'term.term_key', '=', 'snapshot.term_key')
            ->leftJoin('dim_advisor as advisor', 'advisor.advisor_key', '=', 'snapshot.advisor_key')
            ->select('snapshot.student_key', 'snapshot.plan_status', 'snapshot.curriculum_key', 'snapshot.registry_status', 'snapshot.department_key', 'advisor.advisor_code', 'term.academic_year')
            ->selectRaw('ROW_NUMBER() OVER (
                PARTITION BY snapshot.student_key
                ORDER BY term.term_order DESC, snapshot.term_key DESC, snapshot.curriculum_key
            ) AS latest');

        $currentStudents = $db->query()->fromSub($latest, 'current_term')->where('latest', 1)->where('registry_status', 'enrolled');
        if ($teacherId !== null) {
            $currentStudents->where('advisor_code', $teacherId);
        }
        if ($departmentId !== null) {
            $currentStudents->where('department_key', $departmentId);
        }
        foreach ((clone $currentStudents)->get(['plan_status', 'academic_year']) as $student) {
            $result['enrolled']++;
            $result['academic_year'] = max($result['academic_year'] ?? 0, (int) $student->academic_year);
            if (in_array($student->plan_status, ['on_plan', 'off_plan'], true)) {
                $result['students_by_plan_status'][$student->plan_status]++;
            } else {
                $result['students_by_plan_status']['unknown']++;
            }
        }

        $due = $db->table('fact_student_plan as plan')
            ->joinSub($currentStudents, 'current_student', function ($join): void {
                $join->on('plan.student_key', '=', 'current_student.student_key')
                    ->on('plan.curriculum_key', '=', 'current_student.curriculum_key');
            });
        $result['plan_coverage'] = (clone $due)->distinct()->count('plan.student_key');

        // Code versions share one reason per student and course. A student can have both F and W.
        $eligible = "AND attempt.enrollment_type = 'credit' AND attempt.credit_unit = plan.credit_unit";
        $reasons = $due->where('plan.is_on_plan', 0)
            ->select('plan.student_key', 'plan.subject_code', 'plan.cohort_year')
            ->selectRaw("CASE WHEN plan.plan_course_status = 'not_registered' THEN 1 ELSE 0 END AS never_registered")
            ->selectRaw("EXISTS (
                SELECT 1 FROM fact_student_course AS attempt
                JOIN dim_subject AS version ON version.subject_key = attempt.subject_key
                JOIN dim_grade AS grade ON grade.grade_key = attempt.grade_key
                WHERE attempt.student_key = plan.student_key AND version.subject_code = plan.subject_code
                  AND plan.plan_course_status <> 'not_registered' AND grade.is_pass = 0 AND grade.is_withdrawn = 0 AND grade.grade_key NOT IN (0, 99) {$eligible}
            ) AS f")
            ->selectRaw("EXISTS (
                SELECT 1 FROM fact_student_course AS attempt
                JOIN dim_subject AS version ON version.subject_key = attempt.subject_key
                JOIN dim_grade AS grade ON grade.grade_key = attempt.grade_key
                WHERE attempt.student_key = plan.student_key AND version.subject_code = plan.subject_code
                  AND plan.plan_course_status <> 'not_registered' AND grade.is_withdrawn = 1 {$eligible}
            ) AS w");

        $totals = $db->query()->fromSub($reasons, 'pending')
            ->groupBy('subject_code', 'cohort_year')
            ->select('subject_code', 'cohort_year')
            ->selectRaw('SUM(f) AS f, SUM(w) AS w,
                SUM(CASE WHEN never_registered = 1 AND f = 0 AND w = 0 THEN 1 ELSE 0 END) AS n,
                SUM(CASE WHEN never_registered = 0 AND f = 0 AND w = 0 THEN 1 ELSE 0 END) AS unknown,
                COUNT(*) AS people')
            ->selectSub($db->table('dim_subject as catalog')
                ->select('subject_name_th')
                ->whereColumn('catalog.subject_code', 'pending.subject_code')
                ->orderByDesc('is_latest_version')->orderByDesc('subject_course_year')->orderByDesc('subject_key')->limit(1), 'subject_name');

        $result['courses'] = $db->query()->fromSub($totals, 'course_totals')
            ->orderBy('subject_code')->orderBy('cohort_year')
            ->get()->map(fn ($row): array => [
                'subject_code' => $row->subject_code,
                'subject_name' => $row->subject_name,
                'cohort_year' => (int) $row->cohort_year,
                'f' => (int) $row->f,
                'w' => (int) $row->w,
                'n' => (int) $row->n,
                'unknown' => (int) $row->unknown,
                'people' => (int) $row->people,
            ])->all();

        return $result;
    }
}
