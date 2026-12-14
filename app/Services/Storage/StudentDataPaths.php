<?php

namespace App\Services\Storage;

/**
 * Where each per-student JSON file lives on the data disk.
 *
 * Every reader and writer takes its path from here, so the layout under
 * data/ is defined once. The files are generated from imported grades by
 * StudentGradeJsonGenerator. The file name is the student's id, which never
 * changes; the student code can be edited and is only used to find the
 * student when importing.
 */
final class StudentDataPaths
{
    public const GRAPH_BY_GROUP_DIRECTORY = 'data/graph/by_group';

    /**
     * Directories that hold one {id}.json file per student.
     *
     * @var list<string>
     */
    public const FIXED_DIRECTORIES = [
        'data/grade_attempts',
        'data/enrollments',
        'data/enrollments_not_pass',
        'data/enrollments_pass',
        'data/enrollments_over',
        'data/graph/by_credit',
        'data/graph/by_semester',
    ];

    public static function gradeAttempts(int $studentId): string
    {
        return "data/grade_attempts/{$studentId}.json";
    }

    public static function enrollments(int $studentId): string
    {
        return "data/enrollments/{$studentId}.json";
    }

    public static function enrollmentsNotPass(int $studentId): string
    {
        return "data/enrollments_not_pass/{$studentId}.json";
    }

    public static function enrollmentsPass(int $studentId): string
    {
        return "data/enrollments_pass/{$studentId}.json";
    }

    public static function enrollmentsOver(int $studentId): string
    {
        return "data/enrollments_over/{$studentId}.json";
    }

    public static function graphByCredit(int $studentId): string
    {
        return "data/graph/by_credit/{$studentId}.json";
    }

    public static function graphBySemester(int $studentId): string
    {
        return "data/graph/by_semester/{$studentId}.json";
    }

    /**
     * One file per main course category, numbered from 1.
     */
    public static function graphByGroup(int $studentId, int $number): string
    {
        return self::GRAPH_BY_GROUP_DIRECTORY."/{$studentId}_{$number}.json";
    }

    /**
     * The group graph files of a student, numbered from $from: each one is
     * looked up, not found by listing the directory of every student's files.
     *
     * @return list<string>
     */
    public static function graphByGroupFiles(LocalJsonFileStore $jsonFiles, int $studentId, int $from = 1): array
    {
        return $jsonFiles->numberedFiles(
            fn (int $number): string => self::graphByGroup($studentId, $number),
            $from,
        );
    }

    /**
     * The single-file datasets of a student (the group graphs are listed
     * separately because their count varies).
     *
     * @return list<string>
     */
    public static function fixedFiles(int $studentId): array
    {
        return array_map(
            fn (string $directory): string => "{$directory}/{$studentId}.json",
            self::FIXED_DIRECTORIES,
        );
    }

    /**
     * Cache lock name that serialises writes of one student's files.
     */
    public static function lockName(int $studentId): string
    {
        return "student-json:{$studentId}";
    }
}
