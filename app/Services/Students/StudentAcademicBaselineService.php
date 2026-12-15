<?php

namespace App\Services\Students;

use App\Constants\StudySemester;
use App\Models\Student;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;

class StudentAcademicBaselineService
{
    public function __construct(
        private readonly LocalJsonFileStore $jsonFiles,
    ) {}

    public function resolve(Student $student, ?array $historyRows = null): array
    {
        $fallback = [
            'gpa' => $student->gpa === null ? null : (float) $student->gpa,
            'gpax' => (float) ($student->gpax ?? 0),
            'credits' => (int) ($student->passed_credits ?? 0),
        ];
        if ($historyRows === null && $student->id !== null) {
            $historyRows = $this->jsonFiles->read(
                StudentDataPaths::graphBySemester((int) $student->id)
            );
        }

        $history = array_values(array_filter(
            $historyRows ?? [],
            fn (mixed $row): bool => is_array($row),
        ));

        if ($history === []) {
            return $fallback;
        }

        usort($history, fn (array $left, array $right): int => $this->termOrder($left) <=> $this->termOrder($right));
        $latest = $history[array_key_last($history)];
        $credits = array_sum(array_map(
            fn (array $row): float => $this->termCredits($row),
            $history,
        ));
        $gpa = is_numeric($latest['gpa'] ?? null)
            ? (float) $latest['gpa']
            : $fallback['gpa'];
        $exact = $student->id === null ? null : $this->attemptTotals((int) $student->id);

        // The stored GPAX is rounded to two places; multiplied back by the
        // credits it shifts a prediction, so use the unrounded points.
        if ($exact !== null) {
            return [
                'gpa' => $gpa,
                'gpax' => $exact['points'] / $exact['credits'],
                'credits' => (int) round($exact['credits']),
            ];
        }

        return [
            'gpa' => $gpa,
            'gpax' => is_numeric($latest['gpax'] ?? null)
                ? (float) $latest['gpax']
                : $fallback['gpax'],
            'credits' => $credits > 0
                ? (int) round($credits)
                : $fallback['credits'],
        ];
    }

    /**
     * Grade points and credits of the attempts GPAX counts (credit type with
     * a grade point), or null when there are none stored.
     *
     * @return array{points: float, credits: float}|null
     */
    private function attemptTotals(int $studentId): ?array
    {
        $payload = $this->jsonFiles->read(StudentDataPaths::gradeAttempts($studentId));
        $attempts = is_array($payload)
            ? (array_is_list($payload) ? $payload : ($payload['grade_attempts'] ?? []))
            : [];
        $points = 0.0;
        $credits = 0.0;

        foreach (is_array($attempts) ? $attempts : [] as $attempt) {
            if (! is_array($attempt)
                || ($attempt['enrollment_type'] ?? 'credit') !== 'credit'
                || ! is_numeric($attempt['grade_point'] ?? null)
                || ! is_numeric($attempt['credit'] ?? null)) {
                continue;
            }

            $points += (float) $attempt['grade_point'] * (float) $attempt['credit'];
            $credits += (float) $attempt['credit'];
        }

        return $credits > 0 ? ['points' => $points, 'credits' => $credits] : null;
    }

    private function termCredits(array $row): float
    {
        $credits = $row['gpa_credits'] ?? $row['credits'] ?? 0;

        return is_numeric($credits) ? max(0, (float) $credits) : 0;
    }

    private function termOrder(array $row): array
    {
        $year = $row['academic_year'] ?? $row['semester_year'] ?? $row['study_year'] ?? 0;
        $semesterOrder = $row['semester_order'] ?? null;

        if (! is_numeric($semesterOrder)) {
            $semesterOrder = StudySemester::fromInput((string) ($row['semester'] ?? '')) ?? 0;
        }

        return [(int) $year, (int) $semesterOrder];
    }
}
