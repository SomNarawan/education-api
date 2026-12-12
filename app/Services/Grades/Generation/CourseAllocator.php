<?php

namespace App\Services\Grades\Generation;

/**
 * Groups a student's attempts by course and places each course in a slot of
 * the study plan. Courses that fit nowhere are "over" the plan.
 */
class CourseAllocator
{
    /**
     * One aggregate per course: its attempts in study order, the latest one,
     * and whether any attempt passed.
     *
     * @return array<string, array<string, mixed>>
     */
    public function aggregate(array $attempts): array
    {
        $groups = [];

        foreach ($attempts as $attempt) {
            $groups['course:'.$attempt['course_code']][] = $attempt;
        }

        $aggregates = [];

        foreach ($groups as $courseAttempts) {
            usort($courseAttempts, fn (array $left, array $right) => GradeValues::attemptOrder($left) <=> GradeValues::attemptOrder($right));
            $latest = $courseAttempts[array_key_last($courseAttempts)];
            $courseCode = (string) $latest['course_code'];
            $aggregates['course:'.$courseCode] = [
                'course_code' => $courseCode,
                'credit' => is_numeric($latest['credit'] ?? null)
                    ? (float) $latest['credit']
                    : null,
                'enrollment_type' => $latest['enrollment_type'],
                'is_in_plan' => (bool) ($latest['_is_in_plan'] ?? true),
                'attempts' => $courseAttempts,
                'latest' => $latest,
                'is_passed' => count(array_filter(
                    $courseAttempts,
                    fn (array $attempt) => in_array($attempt['grade_letter'], GradeValues::PASS_GRADES, true),
                )) > 0,
            ];
        }

        return $aggregates;
    }

    /**
     * Fills fixed slots first, then flexible groups (passed courses before
     * failed ones, oldest first), then a FREE slot for passed leftovers.
     *
     * @return array{0: array, 1: array<string, array>, 2: list<array>} slots, assigned by course code, over
     */
    public function allocate(array $slots, array $aggregates): array
    {
        $assigned = [];

        foreach ($aggregates as $aggregate) {
            $courseCode = $aggregate['course_code'];
            if (! $aggregate['is_in_plan']) {
                continue;
            }

            foreach ($slots as $slotIndex => $slot) {
                if (PlanSlots::isFixed($slot) && GradeValues::normalizeCode($slot['course_code'] ?? '') === $courseCode) {
                    $this->assign($slots, $slotIndex, $aggregate, $assigned);
                    break;
                }
            }
        }

        $remaining = array_filter(
            $aggregates,
            fn (array $aggregate) => $aggregate['is_in_plan']
                && ! isset($assigned[$aggregate['course_code']]),
        );
        uasort($remaining, function (array $left, array $right): int {
            if ($left['is_passed'] !== $right['is_passed']) {
                return $left['is_passed'] ? -1 : 1;
            }

            return GradeValues::attemptOrder($left['latest']) <=> GradeValues::attemptOrder($right['latest']);
        });

        foreach ($remaining as $aggregate) {
            $courseCode = $aggregate['course_code'];
            foreach ($slots as $slotIndex => $slot) {
                $remainingCredit = PlanSlots::allocationRemaining($slot);

                if (! PlanSlots::isFlexible($slot)
                    || ! PlanSlots::matches($courseCode, $slot)
                    || $remainingCredit <= 0
                    || (float) $aggregate['credit'] > $remainingCredit) {
                    continue;
                }

                $this->assign($slots, $slotIndex, $aggregate, $assigned);
                break;
            }
        }

        foreach ($aggregates as $aggregate) {
            $courseCode = $aggregate['course_code'];
            if (isset($assigned[$courseCode])
                || ! $aggregate['is_in_plan']
                || ! GradeValues::completesCredit($aggregate)) {
                continue;
            }

            foreach ($slots as $slotIndex => $slot) {
                if (GradeValues::normalizeCode($slot['course_code'] ?? '') !== 'FREE'
                    || PlanSlots::allocationRemaining($slot) <= 0
                    || (float) $aggregate['credit'] > PlanSlots::allocationRemaining($slot)) {
                    continue;
                }

                $this->assign($slots, $slotIndex, $aggregate, $assigned);
                break;
            }
        }

        $over = [];

        foreach ($aggregates as $aggregate) {
            $courseCode = $aggregate['course_code'];
            if (isset($assigned[$courseCode])) {
                continue;
            }

            $over[] = [
                'aggregate' => $aggregate,
                'possible_slot' => $aggregate['is_in_plan']
                    ? PlanSlots::possibleSlot($courseCode, $slots)
                    : null,
            ];
        }

        return [$slots, $assigned, $over];
    }

    private function assign(array &$slots, int $slotIndex, array $aggregate, array &$assigned): void
    {
        $courseCode = $aggregate['course_code'];
        $slots[$slotIndex]['_assigned_codes'][] = $courseCode;
        $slots[$slotIndex]['_allocated_credit'] += min(
            (float) $aggregate['credit'],
            PlanSlots::allocationRemaining($slots[$slotIndex]),
        );

        if (GradeValues::completesCredit($aggregate)) {
            $slots[$slotIndex]['_completed_credit'] += min(
                (float) $aggregate['credit'],
                PlanSlots::remaining($slots[$slotIndex]),
            );
        }

        $assigned[$courseCode] = [
            'aggregate' => $aggregate,
            'slot' => $slots[$slotIndex],
            'slot_index' => $slotIndex,
        ];
    }
}
