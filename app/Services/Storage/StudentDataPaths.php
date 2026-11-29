<?php

namespace App\Services\Storage;

/**
 * Where each per-student JSON file lives on the data disk.
 *
 * Every reader and writer takes its path from here, so the layout under
 * data/ is defined once. The files are generated from imported grades by
 * StudentGradeJsonGenerator; the student code is the file name.
 */
final class StudentDataPaths
{
    public const GRAPH_BY_GROUP_DIRECTORY = 'data/graph/by_group';

    public static function gradeAttempts(string $studentCode): string
    {
        return "data/grade_attempts/{$studentCode}.json";
    }

    public static function enrollments(string $studentCode): string
    {
        return "data/enrollments/{$studentCode}.json";
    }

    public static function enrollmentsNotPass(string $studentCode): string
    {
        return "data/enrollments_not_pass/{$studentCode}.json";
    }

    public static function enrollmentsPass(string $studentCode): string
    {
        return "data/enrollments_pass/{$studentCode}.json";
    }

    public static function enrollmentsOver(string $studentCode): string
    {
        return "data/enrollments_over/{$studentCode}.json";
    }

    public static function graphByCredit(string $studentCode): string
    {
        return "data/graph/by_credit/{$studentCode}.json";
    }

    public static function graphBySemester(string $studentCode): string
    {
        return "data/graph/by_semester/{$studentCode}.json";
    }

    /**
     * One file per main course category, numbered from 1.
     */
    public static function graphByGroup(string $studentCode, int $number): string
    {
        return self::GRAPH_BY_GROUP_DIRECTORY."/{$studentCode}_{$number}.json";
    }

    public static function isGraphByGroupOf(string $path, string $studentCode): bool
    {
        return preg_match('/\/'.preg_quote($studentCode, '/').'_\d+\.json$/', $path) === 1;
    }

    /**
     * The single-file datasets of a student (the group graphs are listed
     * separately because their count varies).
     *
     * @return list<string>
     */
    public static function fixedFiles(string $studentCode): array
    {
        return [
            self::gradeAttempts($studentCode),
            self::enrollments($studentCode),
            self::enrollmentsNotPass($studentCode),
            self::enrollmentsPass($studentCode),
            self::enrollmentsOver($studentCode),
            self::graphByCredit($studentCode),
            self::graphBySemester($studentCode),
        ];
    }

    /**
     * Cache lock name that serialises writes of one student's files.
     */
    public static function lockName(string $studentCode): string
    {
        return "student-json:{$studentCode}";
    }
}
