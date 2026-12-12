<?php

namespace App\Services\Grades\Generation;

/**
 * Builds the graph files: credits and GPA in and over the plan, GPA per
 * term, and one file per main course category broken down into its
 * sub-categories and groups.
 */
class GradeGraphBuilder
{
    public function byCredit(
        array $assigned,
        array $over,
        float $totalCredits,
        float|int $creditsStudy,
        float|int $creditsOver,
    ): array {
        return [
            [
                'type' => 'credit_study',
                'credits_study' => GradeValues::number($creditsStudy),
                'credits_all' => GradeValues::number($totalCredits),
                'gpa' => GradeValues::gpa(array_column($assigned, 'aggregate')),
            ],
            [
                'type' => 'credit_over',
                'credits_study' => GradeValues::number($creditsOver),
                'credits_all' => GradeValues::number($totalCredits),
                'gpa' => GradeValues::gpa(array_column($over, 'aggregate')),
            ],
        ];
    }

    public function bySemester(array $attempts, array $assigned, array $over): array
    {
        $groups = [];
        $slotByCourse = [];

        foreach ($assigned as $courseCode => $item) {
            $slotByCourse[$courseCode] = $item['slot'];
        }

        foreach ($over as $item) {
            $slotByCourse[$item['aggregate']['course_code']] = $item['possible_slot'];
        }

        foreach ($attempts as $attempt) {
            $key = ((int) $attempt['academic_year']).'-'.((int) $attempt['semester_order']);
            $groups[$key][] = $attempt;
        }

        uksort($groups, function (string $left, string $right): int {
            [$leftYear, $leftSemester] = array_map('intval', explode('-', $left));
            [$rightYear, $rightSemester] = array_map('intval', explode('-', $right));

            return [$leftYear, $leftSemester] <=> [$rightYear, $rightSemester];
        });

        $rows = [];
        $cumulative = [];
        $previousGpax = null;

        foreach ($groups as $termAttempts) {
            array_push($cumulative, ...$termAttempts);
            $first = $termAttempts[0];
            $gpax = GradeValues::gpaFromAttempts($cumulative);
            $diff = $previousGpax === null ? 0 : round($gpax - $previousGpax, 2);
            $credits = array_sum(array_map(
                fn (array $attempt) => $attempt['enrollment_type'] === 'credit'
                    && in_array($attempt['grade_letter'], GradeValues::PASS_GRADES, true)
                        ? (float) $attempt['credit']
                        : 0,
                $termAttempts,
            ));
            $gpaCredits = array_sum(array_map(
                fn (array $attempt) => ($attempt['enrollment_type'] ?? 'credit') === 'credit'
                    && $attempt['grade_point'] !== null
                        ? (float) $attempt['credit']
                        : 0,
                $termAttempts,
            ));
            $enrollments = array_map(function (array $attempt) use ($slotByCourse): array {
                $slot = $slotByCourse[$attempt['course_code']] ?? null;
                $isUnplanned = ! ($attempt['_is_in_plan'] ?? true);

                return [
                    'course_name' => $isUnplanned ? null : PlanSlots::courseName($attempt['course_code'], $slot),
                    'grade_letter' => $attempt['grade_letter'],
                    'credit' => is_numeric($attempt['credit'] ?? null)
                        ? GradeValues::number($attempt['credit'])
                        : null,
                ];
            }, $termAttempts);

            $rows[] = [
                'study_year' => (int) $first['study_year'],
                'semester' => $first['semester'],
                'semester_year' => (int) $first['academic_year'],
                'semester_year_be' => (int) $first['academic_year'] + 543,
                'credits' => GradeValues::number($credits),
                'gpa_credits' => GradeValues::number($gpaCredits),
                'gpa' => GradeValues::gpaFromAttempts($termAttempts),
                'gpax' => $gpax,
                'diff_gpax' => $diff > 0 ? '+'.number_format($diff, 2, '.', '') : GradeValues::number($diff),
                'enrollments' => $enrollments,
            ];
            $previousGpax = $gpax;
        }

        return $rows;
    }

    /**
     * One graph per main category that has a graded course, in plan order.
     *
     * @return list<array>
     */
    public function byGroup(array $slots, array $assigned, array $over): array
    {
        return array_map(
            fn (string $category) => $this->groupGraph($category, $slots, $assigned, $over),
            $this->mainCategories($slots, $assigned, $over),
        );
    }

    private function mainCategories(array $slots, array $assigned, array $over): array
    {
        $categories = [];
        $gradedSlotIndexes = $this->gradedSlotIndexes($assigned, $over);

        foreach ($slots as $slot) {
            if (! isset($gradedSlotIndexes[$slot['_index']])) {
                continue;
            }

            $category = trim((string) ($slot['course_category'] ?? ''));

            if ($category !== '' && ! in_array($category, $categories, true)) {
                $categories[] = $category;
            }
        }

        return $categories;
    }

    private function groupGraph(string $category, array $slots, array $assigned, array $over): array
    {
        $categorySlots = array_values(array_filter(
            $slots,
            fn (array $slot) => ($slot['course_category'] ?? null) === $category,
        ));
        $gradedSlotIndexes = $this->gradedSlotIndexes($assigned, $over);

        $nodes = [[$category, $categorySlots]];
        $seen = [$category => true];

        foreach (['course_sub_category', 'course_group'] as $field) {
            foreach ($categorySlots as $slot) {
                $label = trim((string) ($slot[$field] ?? ''));

                if ($label === ''
                    || isset($seen[$label])
                    || ! isset($gradedSlotIndexes[$slot['_index']])) {
                    continue;
                }

                $seen[$label] = true;
                $nodes[] = [$label, array_values(array_filter(
                    $categorySlots,
                    fn (array $candidate) => ($candidate[$field] ?? null) === $label,
                ))];
            }
        }

        return array_map(
            fn (array $node) => $this->groupSummary($node[0], $node[1], $assigned, $over),
            $nodes,
        );
    }

    private function gradedSlotIndexes(array $assigned, array $over): array
    {
        $indexes = [];

        foreach ($assigned as $item) {
            if (GradeValues::hasAcademicGrade($item['aggregate'])) {
                $indexes[$item['slot_index']] = true;
            }
        }

        foreach ($over as $item) {
            $possibleIndex = $item['possible_slot']['_index'] ?? null;

            if ($possibleIndex !== null && GradeValues::hasAcademicGrade($item['aggregate'])) {
                $indexes[$possibleIndex] = true;
            }
        }

        return $indexes;
    }

    private function groupSummary(string $label, array $slots, array $assigned, array $over): array
    {
        $slotIndexes = array_flip(array_column($slots, '_index'));
        $required = array_sum(array_column($slots, '_required_credit'));
        $completed = array_sum(array_column($slots, '_completed_credit'));
        $aggregates = [];

        foreach ($assigned as $item) {
            if (isset($slotIndexes[$item['slot_index']])) {
                $aggregates[] = $item['aggregate'];
            }
        }

        $overCredits = array_sum(array_map(function (array $item) use ($slotIndexes): float {
            $possibleIndex = $item['possible_slot']['_index'] ?? null;

            return $possibleIndex !== null
                && isset($slotIndexes[$possibleIndex])
                && GradeValues::completesCredit($item['aggregate'])
                    ? (float) $item['aggregate']['credit']
                    : 0;
        }, $over));

        return [
            'course_group' => $label,
            'gpa' => GradeValues::gpa($aggregates),
            'credits' => GradeValues::number($required),
            'completed_credits' => GradeValues::number($completed),
            'remaining_credits' => GradeValues::number(max(0, $required - $completed)),
            'overed_credits' => GradeValues::number($overCredits),
        ];
    }
}
