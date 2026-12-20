<?php

namespace App\Services\Grades;

use App\Constants\StudySemester;
use App\Services\Grades\Generation\GradeAttemptStore;
use App\Services\Grades\Generation\GradeValues;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;

/**
 * Lists a student's stored grades one per course and term, the unit an admin
 * can remove, with the course names the generated enrollments show.
 */
class StudentGradeAttemptList
{
    public function __construct(
        private readonly GradeAttemptStore $attempts,
        private readonly LocalJsonFileStore $jsonFiles,
    ) {}

    /**
     * @return list<array<string, mixed>> in study order; empty without grades
     */
    public function get(int $studentId): array
    {
        $attempts = $this->attempts->attempts($studentId) ?? [];

        if ($attempts === []) {
            return [];
        }

        $names = $this->courseNames($studentId);

        return array_map(function (array $attempt) use ($names): array {
            $courseCode = (string) ($attempt['course_code'] ?? '');
            $academicYear = (int) ($attempt['academic_year'] ?? 0);
            $semester = (int) ($attempt['semester_order'] ?? 0);

            return [
                'course_code' => $courseCode,
                'course_name' => $names[GradeValues::normalizeCode($courseCode)] ?? null,
                'grade_letter' => $attempt['grade_letter'] ?? null,
                'academic_year' => $academicYear,
                'academic_year_be' => $academicYear + 543,
                'semester' => $semester,
                'semester_name' => in_array($semester, StudySemester::values(), true)
                    ? StudySemester::nameTh($semester)
                    : null,
            ];
        }, $attempts);
    }

    /**
     * @return array<string, string> name by normalized course code
     */
    private function courseNames(int $studentId): array
    {
        $names = [];

        foreach ($this->jsonFiles->read(StudentDataPaths::enrollments($studentId)) ?? [] as $record) {
            if (isset($record['course_code'], $record['course_name'])) {
                $names[GradeValues::normalizeCode($record['course_code'])] = (string) $record['course_name'];
            }
        }

        return $names;
    }
}
