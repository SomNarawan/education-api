<?php

namespace App\Services\Grades\Generation;

/**
 * Builds the rows of the enrollments, enrollments_not_pass,
 * enrollments_pass and enrollments_over files.
 */
class EnrollmentRecordBuilder
{
    public const REQUIREMENT_FIXED = 'รายวิชาบังคับ';

    /** A slot the student fills with courses of their choice up to its credits. */
    public const REQUIREMENT_ELECTIVE = 'เลือกเรียนให้ครบตามหน่วยกิตที่กำหนด';

    /**
     * Every slot with its courses, a planned row for credits still open, and
     * the courses over the plan.
     */
    public function enrollments(array $slots, array $assigned, array $over): array
    {
        $rows = [];

        foreach ($slots as $slot) {
            foreach ($slot['_assigned_codes'] as $courseCode) {
                $aggregate = $assigned[$courseCode]['aggregate'] ?? null;

                if ($aggregate !== null) {
                    $rows[] = $this->record($aggregate, $slot);
                }
            }

            $remainingCredit = PlanSlots::allocationRemaining($slot);

            if ($remainingCredit > 0) {
                $rows[] = $this->plannedRecord($slot, $remainingCredit);
            }
        }

        foreach ($over as $item) {
            $rows[] = $this->record($item['aggregate'], $item['possible_slot']);
        }

        return $rows;
    }

    /**
     * Slots due by the latest imported term that still lack credits: their
     * failed courses, or the planned row when nothing was taken.
     *
     * @param  array{0: int, 1: int}  $latestPeriod  study year and semester order
     */
    public function notPass(array $slots, array $assigned, array $latestPeriod): array
    {
        $rows = [];

        foreach ($slots as $slot) {
            if (! $this->isDue($slot, $latestPeriod) || PlanSlots::remaining($slot) <= 0) {
                continue;
            }

            $failedRows = [];

            foreach ($slot['_assigned_codes'] as $courseCode) {
                $aggregate = $assigned[$courseCode]['aggregate'] ?? null;

                if ($aggregate !== null && ! GradeValues::completesCredit($aggregate)) {
                    $failedRows[] = $this->record($aggregate, $slot);
                }
            }

            if ($failedRows !== []) {
                array_push($rows, ...$failedRows);
            } else {
                $rows[] = $this->plannedRecord($slot, PlanSlots::remaining($slot));
            }
        }

        return $rows;
    }

    /**
     * Courses passed after an earlier failure.
     */
    public function passedAfterFailure(array $aggregates, array $assigned): array
    {
        $rows = [];

        foreach ($aggregates as $aggregate) {
            $courseCode = $aggregate['course_code'];
            $seenFailure = false;
            $recovered = false;

            foreach ($aggregate['attempts'] as $attempt) {
                if (in_array($attempt['grade_letter'], GradeValues::FAIL_GRADES, true)) {
                    $seenFailure = true;
                } elseif ($seenFailure && in_array($attempt['grade_letter'], GradeValues::PASS_GRADES, true)) {
                    $recovered = true;
                }
            }

            if ($recovered) {
                $rows[] = $this->record($aggregate, $assigned[$courseCode]['slot'] ?? null);
            }
        }

        return $rows;
    }

    public function overRecords(array $over): array
    {
        return array_map(
            fn (array $item) => $this->record($item['aggregate'], $item['possible_slot']),
            $over,
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function latestPeriod(array $attempts): array
    {
        $latest = $attempts[array_key_last($attempts)];

        return [(int) $latest['study_year'], (int) $latest['semester_order']];
    }

    public function sort(array $records): array
    {
        usort($records, fn (array $left, array $right): int => [
            $left['study_year'] ?? 0,
            $left['semester_order'] ?? 0,
            $left['course_code'] ?? '',
        ] <=> [
            $right['study_year'] ?? 0,
            $right['semester_order'] ?? 0,
            $right['course_code'] ?? '',
        ]);

        return $records;
    }

    private function record(array $aggregate, ?array $slot): array
    {
        $latest = $aggregate['latest'];
        $isUnplanned = ! ($aggregate['is_in_plan'] ?? true);
        $gradeLetters = array_column($aggregate['attempts'], 'grade_letter');
        $gradePoints = array_map(
            fn (array $attempt) => $attempt['grade_point'] === null
                ? 'null'
                : GradeValues::number($attempt['grade_point']),
            $aggregate['attempts'],
        );

        return [
            'study_year' => (int) $latest['study_year'],
            'semester' => $latest['semester'],
            'semester_year' => (int) $latest['academic_year'],
            'semester_year_be' => (int) $latest['academic_year'] + 543,
            'semester_order' => (int) $latest['semester_order'],
            'study_period' => 'ปีที่ '.((int) $latest['study_year']).' '.$latest['semester'],
            'course_code' => GradeValues::mappedCourseCode($aggregate['course_code']),
            'course_name' => $isUnplanned ? null : PlanSlots::courseName($aggregate['course_code'], $slot),
            'course_category' => $isUnplanned ? null : ($slot['course_category'] ?? 'นอกหลักสูตร'),
            'course_sub_category' => $isUnplanned ? null : ($slot['course_sub_category'] ?? null),
            'course_group' => $isUnplanned ? null : $this->courseGroup($slot),
            'course_requirement' => $isUnplanned ? null : $this->courseRequirement($slot),
            'grade_letter' => implode(', ', $gradeLetters),
            'grade_point' => count($gradePoints) === 1 ? $gradePoints[0] : implode(', ', $gradePoints),
            'enrollment_type' => $aggregate['enrollment_type'],
            'credit' => is_numeric($aggregate['credit'] ?? null)
                ? GradeValues::number($aggregate['credit'])
                : null,
            'credit_unit' => $slot['credit_unit'] ?? 'credits',
        ];
    }

    private function plannedRecord(array $slot, float $remainingCredit): array
    {
        return [
            'study_year' => (int) ($slot['plan_study_year'] ?? 0),
            'semester' => $slot['plan_semester'] ?? '-',
            'semester_year' => isset($slot['plan_year']) ? (int) $slot['plan_year'] : null,
            'semester_year_be' => isset($slot['plan_year_be']) ? (int) $slot['plan_year_be'] : null,
            'semester_order' => (int) ($slot['plan_semester_order'] ?? 0),
            'study_period' => $slot['plan_study_period'] ?? null,
            'course_code' => GradeValues::mappedCourseCode($slot['course_code'] ?? null),
            'course_name' => $slot['course_name'] ?? '-',
            'course_category' => $slot['course_category'] ?? '-',
            'course_sub_category' => $slot['course_sub_category'] ?? null,
            'course_group' => $this->courseGroup($slot),
            'course_requirement' => $this->courseRequirement($slot),
            'grade_letter' => null,
            'grade_point' => null,
            'enrollment_type' => $slot['enrollment_type'] ?? 'credit',
            'credit' => GradeValues::number($remainingCredit),
            'credit_unit' => $slot['credit_unit'] ?? 'credits',
        ];
    }

    private function isDue(array $slot, array $latestPeriod): bool
    {
        $slotPeriod = [
            (int) ($slot['plan_study_year'] ?? PHP_INT_MAX),
            (int) ($slot['plan_semester_order'] ?? PHP_INT_MAX),
        ];

        return $slotPeriod[0] < $latestPeriod[0]
            || ($slotPeriod[0] === $latestPeriod[0] && $slotPeriod[1] <= $latestPeriod[1]);
    }

    private function courseGroup(?array $slot): ?string
    {
        if ($slot === null) {
            return 'นอกหลักสูตร';
        }

        return $slot['course_group']
            ?? $slot['course_sub_category']
            ?? $slot['course_category']
            ?? null;
    }

    private function courseRequirement(?array $slot): ?string
    {
        if ($slot === null) {
            return null;
        }

        return PlanSlots::isFixed($slot)
            ? self::REQUIREMENT_FIXED
            : self::REQUIREMENT_ELECTIVE;
    }
}
