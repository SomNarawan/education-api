<?php

namespace App\Services\Grades\Generation;

use App\Exceptions\GradeImportRowException;
use RuntimeException;

/**
 * A study plan row is a slot: either one fixed course (an 8-digit code) or a
 * flexible group (a code with X, or a list of courses) to fill with a number
 * of credits. Slots carry their progress in the _-prefixed keys.
 */
final class PlanSlots
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function fromPlanRows(array $planRows): array
    {
        return array_map(
            fn (array $row, int $index) => [
                ...$row,
                '_index' => $index,
                '_required_credit' => (float) ($row['credit'] ?? 0),
                '_completed_credit' => 0.0,
                '_allocated_credit' => 0.0,
                '_assigned_codes' => [],
            ],
            $planRows,
            array_keys($planRows),
        );
    }

    /**
     * Marks the rows of a requirement counted in hours (such as training), so
     * their value is not read as credits.
     *
     * @param  list<int>  $hourNodeIds
     */
    public static function withCreditUnits(array $planRows, array $hourNodeIds): array
    {
        return array_map(fn (array $row): array => [
            ...$row,
            'credit_unit' => in_array((int) ($row['curriculum_structure_node_id'] ?? 0), $hourNodeIds, true)
                ? 'hours'
                : 'credits',
        ], $planRows);
    }

    public static function isFixed(array $slot): bool
    {
        $code = GradeValues::normalizeCode($slot['course_code'] ?? '');

        return preg_match('/^\d+$/', $code) === 1 && ! is_array($slot['courses'] ?? null);
    }

    public static function isFlexible(array $slot): bool
    {
        $code = GradeValues::normalizeCode($slot['course_code'] ?? '');

        return str_contains($code, 'X') || (is_array($slot['courses'] ?? null) && $slot['courses'] !== []);
    }

    public static function matches(string $courseCode, array $slot): bool
    {
        $plannedCode = GradeValues::normalizeCode($slot['course_code'] ?? '');

        if (str_contains($plannedCode, 'X')) {
            $pattern = '/^'.str_replace('X', '\\d', preg_quote($plannedCode, '/')).'$/';

            if (preg_match($pattern, $courseCode) === 1) {
                return true;
            }
        }

        foreach (($slot['courses'] ?? []) as $course) {
            if (is_array($course) && GradeValues::normalizeCode($course['course_code'] ?? '') === $courseCode) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first slot the course could belong to, used to describe courses
     * that did not fit anywhere.
     */
    public static function possibleSlot(string $courseCode, array $slots): ?array
    {
        foreach ($slots as $slot) {
            if ((self::isFixed($slot) && GradeValues::normalizeCode($slot['course_code'] ?? '') === $courseCode)
                || (self::isFlexible($slot) && self::matches($courseCode, $slot))) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Credits still to pass.
     */
    public static function remaining(array $slot): float
    {
        return max(0, ((float) $slot['_required_credit']) - ((float) $slot['_completed_credit']));
    }

    /**
     * Credits not yet taken by any course, passed or not.
     */
    public static function allocationRemaining(array $slot): float
    {
        return max(0, ((float) $slot['_required_credit']) - ((float) $slot['_allocated_credit']));
    }

    public static function courseName(string $courseCode, ?array $slot): string
    {
        if ($slot === null) {
            return $courseCode;
        }

        foreach (($slot['courses'] ?? []) as $course) {
            if (is_array($course) && GradeValues::normalizeCode($course['course_code'] ?? '') === $courseCode) {
                return (string) ($course['course_name'] ?? $courseCode);
            }
        }

        return (string) ($slot['course_name'] ?? $courseCode);
    }

    /**
     * Sets each attempt's credit from the plan and marks whether the course
     * is in it. A course missing from the plan is an error unless allowed.
     */
    public static function withPlanCredits(array $attempts, array $planRows, bool $allowOutsidePlan = false): array
    {
        return array_map(function (array $attempt) use ($planRows, $allowOutsidePlan): array {
            $courseCode = GradeValues::normalizeCode($attempt['course_code'] ?? '');
            $planCourse = self::planCourse($planRows, $courseCode);

            if ($planCourse === null) {
                if ($allowOutsidePlan) {
                    $attempt['_is_in_plan'] = false;
                    unset($attempt['_source_row'], $attempt['_source_values']);

                    return $attempt;
                }

                $message = __('errors.import.grade_course_not_found', ['course' => $courseCode]);

                throw isset($attempt['_source_row'])
                    ? new GradeImportRowException((int) $attempt['_source_row'], $message)
                    : new RuntimeException($message);
            }

            $attempt['_is_in_plan'] = true;
            $attempt['credit'] = is_numeric($planCourse['credit'] ?? null)
                ? (float) $planCourse['credit']
                : null;
            unset($attempt['_source_row'], $attempt['_source_values']);

            return $attempt;
        }, $attempts);
    }

    private static function planCourse(array $planRows, string $courseCode): ?array
    {
        foreach ($planRows as $row) {
            if (GradeValues::normalizeCode($row['course_code'] ?? '') === $courseCode) {
                return $row;
            }

            foreach (($row['courses'] ?? []) as $course) {
                if (is_array($course)
                    && GradeValues::normalizeCode($course['course_code'] ?? '') === $courseCode) {
                    return $course;
                }
            }
        }

        return null;
    }
}
