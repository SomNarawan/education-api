<?php

namespace App\Jobs;

use App\Constants\Status;
use App\Helpers\UserMessage;
use App\Models\DataImport;
use App\Models\Student;
use App\Services\Grades\GradeImportFileReader;
use App\Services\Grades\GradeImportResultWriter;
use App\Services\Grades\GradeImportStudentRowsProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessGradeImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Seconds a worker may spend on one import (7,000 rows took 7.5 minutes).
     * Must stay below the queue's retry_after (config/queue.php): a job still
     * running at retry_after is handed to another worker, which marked the
     * import failed while the first was still importing it.
     */
    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $importId,
        public readonly string $sourcePath,
    ) {}

    public function handle(
        GradeImportFileReader $reader,
        GradeImportResultWriter $resultWriter,
        GradeImportStudentRowsProcessor $studentRowsProcessor,
    ): void {
        $import = DataImport::query()->find($this->importId);

        if ($import === null) {
            return;
        }

        $import->update([
            'status' => Status::PROCESSING,
            'error_message' => null,
            // When the work starts, not when the file was queued.
            'started_at' => now(),
        ]);

        try {
            $readResult = $reader->readWithFailures(
                Storage::disk('local')->path($this->sourcePath),
            );
            $rows = $readResult['rows'];
            $groupedRows = [];

            foreach ($rows as $row) {
                $groupedRows[$row['student_code']][] = $row;
            }

            // The file names students by code; from here on the id is used.
            $students = Student::query()
                ->whereIn('student_code', array_keys($groupedRows))
                ->get(['id', 'student_code', 'entry_year', 'is_international', 'curriculum_id', 'study_plan_id'])
                ->keyBy(fn (Student $student): string => (string) $student->student_code);
            $successRows = [];
            $failedRows = array_map(
                fn (array $failure): array => [
                    ...$failure['values'],
                    $failure['error'],
                ],
                $readResult['failed_rows'],
            );

            foreach ($groupedRows as $studentCode => $studentRows) {
                $processed = $studentRowsProcessor->process(
                    $students->get((string) $studentCode),
                    (int) $import->curriculum_id,
                    $import->id,
                    $studentRows,
                );
                array_push($successRows, ...$processed['successful_rows']);
                array_push($failedRows, ...$processed['failed_rows']);
            }

            $resultPath = $resultWriter->write($import->id, $successRows, $failedRows);
            $successCount = count($successRows);
            $failedCount = count($failedRows);
            $import->update([
                'file_result_path' => $resultPath,
                'total_count' => $successCount + $failedCount,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'status' => $failedCount === 0
                    ? Status::COMPLETED
                    : ($successCount > 0 ? Status::COMPLETED_WITH_ERRORS : Status::FAILED),
                'error_message' => null,
                'completed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $import->update([
                'status' => Status::FAILED,
                'error_message' => mb_substr(UserMessage::from($exception, __('errors.import.grade_job_failed')), 0, 4000),
                'completed_at' => now(),
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = $exception instanceof TimeoutExceededException
            ? __('errors.import.grade_job_timed_out', ['minutes' => intdiv($this->timeout, 60)])
            : __('errors.import.grade_job_failed');

        // An import that has already finished keeps its result.
        DataImport::query()
            ->whereKey($this->importId)
            ->whereIn('status', [Status::QUEUED, Status::PROCESSING])
            ->update([
                'status' => Status::FAILED,
                'error_message' => mb_substr($message, 0, 4000),
                'completed_at' => now(),
            ]);
    }
}
