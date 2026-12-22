<?php

namespace App\Services\Grades;

use App\Exceptions\GradeImportRowException;
use App\Helpers\UserMessage;
use App\Models\Student;
use Throwable;

class GradeImportStudentRowsProcessor
{
    public function __construct(
        private readonly StudentGradePlanResolver $planResolver,
        private readonly StudentGradeJsonGenerator $generator,
        private readonly GradeImportPeriodCheck $periodCheck,
    ) {}

    public function process(
        ?Student $student,
        int $curriculumId,
        int $importId,
        array $rows,
    ): array {
        $successfulRows = [];
        $failedRows = [];
        $pendingRows = array_values($rows);

        try {
            $resolvedPlan = $this->planResolver->resolve($student, $curriculumId, forGradeImport: true);
        } catch (Throwable $exception) {
            report($exception);

            return [
                'successful_rows' => [],
                'failed_rows' => $this->failedRows($pendingRows, $exception),
            ];
        }

        [$pendingRows, $failedRows] = $this->withoutUnstudiedTerms($student, $pendingRows);
        [$pendingRows, $conflictingRows] = $this->withoutConflictingRows($pendingRows);
        $failedRows = [...$failedRows, ...$conflictingRows];

        while ($pendingRows !== []) {
            try {
                // resolve() above has thrown if the student is missing.
                $this->generator->generate(
                    (int) $student->id,
                    $pendingRows,
                    $resolvedPlan['courses'],
                    $resolvedPlan['study_plan_id'],
                    $importId,
                );

                $successfulRows = array_map(
                    fn (array $row): array => $row['_source_values'],
                    $pendingRows,
                );
                break;
            } catch (GradeImportRowException $exception) {
                $failedIndex = $this->rowIndex($pendingRows, $exception->sourceRow);

                if ($failedIndex === null) {
                    $failedRows = [
                        ...$failedRows,
                        ...$this->failedRows($pendingRows, $exception),
                    ];
                    break;
                }

                $failedRow = $pendingRows[$failedIndex];
                $failedRows[] = [
                    ...$failedRow['_source_values'],
                    $exception->getMessage(),
                ];
                unset($pendingRows[$failedIndex]);
                $pendingRows = array_values($pendingRows);
            } catch (Throwable $exception) {
                report($exception);
                $failedRows = [
                    ...$failedRows,
                    ...$this->failedRows($pendingRows, $exception),
                ];
                break;
            }
        }

        return [
            'successful_rows' => $successfulRows,
            'failed_rows' => $failedRows,
        ];
    }

    /**
     * Splits off rows of a term the student cannot have studied, with the
     * reason, so they are reported instead of shifting the study years.
     *
     * @return array{0: array, 1: array} rows to import, failed result rows
     */
    private function withoutUnstudiedTerms(Student $student, array $rows): array
    {
        $importable = [];
        $failed = [];

        foreach ($rows as $row) {
            $reason = $this->periodCheck->reason($student, $row);

            if ($reason === null) {
                $importable[] = $row;

                continue;
            }

            $exception = new GradeImportRowException((int) $row['_source_row'], $reason);
            $failed[] = [...$row['_source_values'], $exception->getMessage()];
        }

        return [$importable, $failed];
    }

    /**
     * Splits off rows that give one course of one term different grades or
     * registration types, since only one of them could be kept. Rows that
     * repeat the same grade are kept: they store one attempt.
     *
     * @return array{0: array, 1: array} rows to import, failed result rows
     */
    private function withoutConflictingRows(array $rows): array
    {
        $key = fn (array $row): string => implode('|', [$row['course_code'], $row['academic_year'], $row['semester_order']]);
        $groups = [];

        foreach ($rows as $row) {
            $groups[$key($row)][] = $row;
        }

        $importable = [];
        $failed = [];

        foreach ($rows as $row) {
            $group = $groups[$key($row)];
            $values = array_unique(array_map(
                fn (array $candidate): string => $candidate['grade_letter'].'|'.$candidate['enrollment_type'],
                $group,
            ));

            if (count($values) === 1) {
                $importable[] = $row;

                continue;
            }

            $reason = __('errors.import.grade_rows_conflict', [
                'course' => $row['course_code'],
                'semester' => $row['semester'],
                'year' => (int) $row['academic_year'] + 543,
                'rows' => implode(', ', array_column($group, '_source_row')),
            ]);
            $exception = new GradeImportRowException((int) $row['_source_row'], $reason);
            $failed[] = [...$row['_source_values'], $exception->getMessage()];
        }

        return [$importable, $failed];
    }

    private function rowIndex(array $rows, int $sourceRow): ?int
    {
        foreach ($rows as $index => $row) {
            if ((int) ($row['_source_row'] ?? 0) === $sourceRow) {
                return $index;
            }
        }

        return null;
    }

    private function failedRows(array $rows, Throwable $exception): array
    {
        return array_map(
            fn (array $row): array => [
                ...$row['_source_values'],
                $this->failureReason($row, $exception),
            ],
            $rows,
        );
    }

    private function failureReason(array $row, Throwable $exception): string
    {
        // Already names its row.
        if ($exception instanceof GradeImportRowException) {
            return $exception->getMessage();
        }

        return __('errors.import.grade_row', [
            'row' => $row['_source_row'],
            'reason' => UserMessage::from($exception, __('errors.import.grade_row_failed')),
        ]);
    }
}
