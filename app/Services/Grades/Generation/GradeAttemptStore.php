<?php

namespace App\Services\Grades\Generation;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;

/**
 * A student's imported grade attempts, kept in data/grade_attempts with the
 * id of the import that last changed them. Older files hold a bare list of
 * attempts, each with its own source_import_id.
 */
class GradeAttemptStore
{
    public function __construct(private readonly LocalJsonFileStore $jsonFiles) {}

    public function attempts(int $studentId): ?array
    {
        return $this->payload($studentId)['grade_attempts'] ?? null;
    }

    public function sourceImportId(int $studentId): ?int
    {
        return $this->payload($studentId)['source_import_id'] ?? null;
    }

    public function write(int $studentId, ?int $sourceImportId, array $attempts): void
    {
        $this->jsonFiles->write(StudentDataPaths::gradeAttempts($studentId), [
            'source_import_id' => $sourceImportId,
            'grade_attempts' => $attempts,
        ]);
    }

    /**
     * Stored attempts plus the new ones; a new attempt for the same course
     * and term replaces the stored one. Sorted in study order.
     */
    public function merge(int $studentId, array $newAttempts): array
    {
        $existing = $this->attempts($studentId) ?? [];

        $merged = [];

        foreach ([...$existing, ...$newAttempts] as $attempt) {
            $key = $this->attemptKey($attempt);
            $merged[$key] = $attempt;
        }

        $attempts = array_values($merged);
        usort($attempts, fn (array $left, array $right) => GradeValues::attemptOrder($left) <=> GradeValues::attemptOrder($right));

        return $attempts;
    }

    public function withoutSourceImportIds(array $attempts): array
    {
        return array_map(function (array $attempt): array {
            unset($attempt['source_import_id']);

            return $attempt;
        }, $attempts);
    }

    private function payload(int $studentId): ?array
    {
        $decoded = $this->jsonFiles->read(StudentDataPaths::gradeAttempts($studentId));

        if ($decoded === null) {
            return null;
        }
        $isLegacyList = is_array($decoded) && array_is_list($decoded);
        $attempts = $isLegacyList
            ? $decoded
            : (is_array($decoded) ? ($decoded['grade_attempts'] ?? []) : []);
        $attempts = is_array($attempts)
            ? array_values(array_filter($attempts, 'is_array'))
            : [];
        $sourceImportId = $isLegacyList
            ? null
            : $this->positiveInteger(is_array($decoded) ? ($decoded['source_import_id'] ?? null) : null);
        $sourceImportId ??= $this->latestAttemptSourceImportId($attempts);

        return [
            'source_import_id' => $sourceImportId,
            'grade_attempts' => $this->withoutSourceImportIds($attempts),
        ];
    }

    private function latestAttemptSourceImportId(array $attempts): ?int
    {
        $importIds = array_filter(array_map(
            fn (array $attempt): ?int => $this->positiveInteger($attempt['source_import_id'] ?? null),
            $attempts,
        ));

        return $importIds === [] ? null : max($importIds);
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * The file holds one student, so the student code is not part of the
     * key: attempts imported before and after a code change still match.
     */
    private function attemptKey(array $attempt): string
    {
        return implode('|', [
            GradeValues::normalizeCode($attempt['course_code'] ?? ''),
            $attempt['academic_year'] ?? 0,
            $attempt['semester_order'] ?? 0,
        ]);
    }
}
