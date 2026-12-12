<?php

namespace App\Services\Grades\Generation;

/**
 * Grade letters, course codes and the number formats the generated JSON
 * files use.
 */
final class GradeValues
{
    public const FAIL_GRADES = ['F', 'W', 'NP', 'U'];

    public const PASS_GRADES = ['A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'P', 'S'];

    /** Grades that carry grade points. */
    public const ACADEMIC_GRADES = ['A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'F'];

    public static function normalizeCode(mixed $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim((string) $code)) ?? '');
    }

    /**
     * The code shown for a record: a real course code or a group pattern
     * such as 01355xxx, otherwise "-".
     */
    public static function mappedCourseCode(mixed $code): string
    {
        $value = preg_replace('/\s+/', '', trim((string) $code)) ?? '';

        return preg_match('/^(?:\d{8}|\d{5}x{3})$/i', $value) === 1
            ? $value
            : '-';
    }

    /**
     * Rounded to two places, and an integer when it has no fraction.
     */
    public static function number(float|int|string|null $value): float|int
    {
        $number = round((float) $value, 2);

        return floor($number) === $number ? (int) $number : $number;
    }

    /**
     * Sort key placing attempts in study order.
     */
    public static function attemptOrder(array $attempt): int
    {
        return ((int) ($attempt['academic_year'] ?? 0) * 10) + (int) ($attempt['semester_order'] ?? 0);
    }

    public static function gpaFromAttempts(array $attempts): float|int
    {
        $points = 0.0;
        $credits = 0.0;

        foreach ($attempts as $attempt) {
            if (($attempt['enrollment_type'] ?? 'credit') !== 'credit' || $attempt['grade_point'] === null) {
                continue;
            }

            $credit = (float) $attempt['credit'];
            $points += ((float) $attempt['grade_point']) * $credit;
            $credits += $credit;
        }

        return $credits > 0 ? round($points / $credits, 2) : 0;
    }

    /**
     * GPA over every attempt of the given course aggregates.
     */
    public static function gpa(array $aggregates): float|int
    {
        $attempts = [];

        foreach ($aggregates as $aggregate) {
            array_push($attempts, ...$aggregate['attempts']);
        }

        return self::gpaFromAttempts($attempts);
    }

    public static function hasAcademicGrade(array $aggregate): bool
    {
        foreach ($aggregate['attempts'] as $attempt) {
            if (in_array($attempt['grade_letter'] ?? null, self::ACADEMIC_GRADES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A course passed for credit fills its slot in the study plan.
     */
    public static function completesCredit(array $aggregate): bool
    {
        return $aggregate['is_passed'] && $aggregate['enrollment_type'] === 'credit';
    }
}
