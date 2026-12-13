<?php

namespace App\Services\Grades\Generation;

use App\Models\Student;

/**
 * Works out a student's entry year (A.D.) so each attempt can be given its
 * study year. Tries, in order: the student's entry_year, the first two
 * digits of the student code, the study plan's years, the earliest attempt.
 *
 * The student's own entry year comes first: a CMIS study plan's years are
 * those of the curriculum's first intake, so a student who entered later
 * would otherwise be counted from the curriculum's first year (a 2569
 * entrant's 2569 grades in "year 5" of a 2565 curriculum).
 */
class StudyYearResolver
{
    public function entryYear(int $studentId, array $attempts, array $planRows): int
    {
        $standing = $this->studentStanding($studentId);

        return $this->studentEntryYear(
            $standing['entry_year'] ?? null,
            (string) ($standing['student_code'] ?? ''),
        )
            ?? $this->planEntryYear($planRows)
            ?? min(array_column($attempts, 'academic_year'));
    }

    /**
     * Sets study_year on each attempt from its academic year.
     */
    public function withStudyYears(int $studentId, array $attempts, array $planRows): array
    {
        $entryYear = $this->entryYear($studentId, $attempts, $planRows);

        return array_map(
            fn (array $attempt) => [
                ...$attempt,
                'study_year' => max(1, ((int) $attempt['academic_year']) - $entryYear + 1),
            ],
            $attempts,
        );
    }

    /**
     * The student's own entry year (C.E.): entry_year, else the first two
     * digits of the student code. Null when neither gives a year.
     */
    public function studentEntryYear(mixed $entryYear, string $studentCode): ?int
    {
        $year = $this->normalizeAcademicYear(is_numeric($entryYear) ? (int) $entryYear : 0);

        if ($year !== null) {
            return $year;
        }

        return preg_match('/^(\d{2})/', $studentCode, $matches) === 1
            ? $this->normalizeAcademicYear((int) $matches[1])
            : null;
    }

    private function studentStanding(int $studentId): ?array
    {
        return Student::query()
            ->whereKey($studentId)
            ->first(['student_code', 'entry_year', 'study_year', 'study_semester'])
            ?->only(['student_code', 'entry_year', 'study_year', 'study_semester']);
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
