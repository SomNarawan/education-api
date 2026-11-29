<?php

namespace App\Services\Grades\Generation;

use App\Models\Student;
use Illuminate\Support\Facades\Schema;

/**
 * Works out a student's entry year (A.D.) so each attempt can be given its
 * study year. Tries, in order: the study plan's years, the student's
 * entry_year, the first two digits of the student code, the earliest attempt.
 */
class StudyYearResolver
{
    public function entryYear(string $studentCode, array $attempts, array $planRows): int
    {
        $planEntryYear = $this->planEntryYear($planRows);

        if ($planEntryYear !== null) {
            return $planEntryYear;
        }

        $standing = $this->studentStanding($studentCode);
        $entryYear = is_numeric($standing['entry_year'] ?? null)
            ? (int) $standing['entry_year']
            : 0;
        $normalizedEntryYear = $this->normalizeAcademicYear($entryYear);

        if ($normalizedEntryYear !== null) {
            return $normalizedEntryYear;
        }

        $studentEntryYear = preg_match('/^(\d{2})/', $studentCode, $matches) === 1
            ? $this->normalizeAcademicYear((int) $matches[1])
            : null;

        if ($studentEntryYear !== null) {
            return $studentEntryYear;
        }

        return min(array_column($attempts, 'academic_year'));
    }

    /**
     * Sets study_year on each attempt from its academic year.
     */
    public function withStudyYears(string $studentCode, array $attempts, array $planRows): array
    {
        $entryYear = $this->entryYear($studentCode, $attempts, $planRows);

        return array_map(
            fn (array $attempt) => [
                ...$attempt,
                'study_year' => max(1, ((int) $attempt['academic_year']) - $entryYear + 1),
            ],
            $attempts,
        );
    }

    private function studentStanding(string $studentCode): ?array
    {
        if (! Schema::hasTable('students')) {
            return null;
        }

        return Student::query()
            ->where('student_code', $studentCode)
            ->first(['entry_year', 'study_year', 'study_semester'])
            ?->only(['entry_year', 'study_year', 'study_semester']);
    }

    private function planEntryYear(array $planRows): ?int
    {
        $entryYears = [];

        foreach ($planRows as $row) {
            if (! is_numeric($row['plan_year_be'] ?? null)) {
                continue;
            }

            $planYear = $this->normalizeAcademicYear((int) $row['plan_year_be']);

            if ($planYear === null) {
                continue;
            }

            $studyYear = is_numeric($row['plan_study_year'] ?? null)
                ? max(1, (int) $row['plan_study_year'])
                : 1;
            $entryYears[] = $planYear - $studyYear + 1;
        }

        return $entryYears === [] ? null : min($entryYears);
    }

    private function normalizeAcademicYear(int $year): ?int
    {
        if ($year >= 2400) {
            return $year - 543;
        }

        if ($year >= 1900) {
            return $year;
        }

        if ($year >= 1 && $year <= 99) {
            return $year + 1957;
        }

        return null;
    }
}
