<?php

namespace App\Services\Students;

use App\Actions\Students\SaveStudent;
use App\Constants\Status;
use App\Helpers\UserMessage;
use App\Models\DataImport;
use App\Models\ImportType;
use App\Models\Student;
use App\Models\StudentStatus;
use App\Services\AcademicCalendars\AcademicCalendarPeriodResolver;
use App\Services\Students\Import\StudentImportReader;
use App\Services\Students\Import\StudentImportReferences;
use App\Services\Students\Import\StudentImportResultWriter;
use App\Services\Students\Import\StudentImportRowMapper;
use App\Services\Students\Import\StudentImportSelection;
use App\Services\Students\Import\StudentImportTemplate;
use App\Services\StudyPlans\StudentStudyPlanService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports students from the Excel template. Each row is saved or reported on
 * its own; the import record and a result workbook say which rows failed and
 * why. The file format is in Import/StudentImportLayout.
 */
class StudentImportService
{
    public function __construct(
        private readonly SaveStudent $saveStudent,
        private readonly StudentStudyPlanService $studyPlans,
        private readonly StudentImportTemplate $template,
        private readonly StudentImportReader $reader,
        private readonly StudentImportReferences $references,
        private readonly StudentImportRowMapper $rowMapper,
        private readonly StudentImportResultWriter $resultWriter,
        private readonly StudentImportSelection $selection,
        private readonly AcademicCalendarPeriodResolver $calendarResolver,
    ) {}

    /**
     * @return string absolute path of a new template workbook
     */
    public function createTemplate(int $curriculumId): string
    {
        return $this->template->create($curriculumId);
    }

    /**
     * moved_count counts existing students whose department, curriculum or
     * study plan the import changed.
     *
     * @return array{import: DataImport, moved_count: int, absolute_path: string, download_name: string}
     */
    public function import(
        UploadedFile $file,
        int $systemDepartmentId,
        int $curriculumId,
        int $studyPlanId,
        string $importedBy,
    ): array {
        $importType = ImportType::query()
            ->where('type', 'student')
            ->where('status', Status::ACTIVE)
            ->first();

        if ($importType === null) {
            throw ValidationException::withMessages([
                'file' => __('errors.import.student_type_missing'),
            ]);
        }

        // A curriculum or plan the drop-downs no longer offer is a form error,
        // reported before anything is recorded.
        [
            'curriculum_code' => $curriculumCode,
            'study_plan_name_th' => $studyPlanNameTh,
            'is_international' => $isInternational,
            'curriculum' => $curriculumDetails,
        ] = $this->selection->resolve($curriculumId, $studyPlanId, $systemDepartmentId);

        $import = DataImport::query()->create([
            'import_type_id' => $importType->id,
            'system_department_id' => $systemDepartmentId,
            'curriculum_id' => $curriculumId,
            'curriculum_code' => $curriculumCode,
            'curriculum_plan_id' => $studyPlanId,
            'curriculum_plan_name_th' => $studyPlanNameTh,
            'file_name' => $file->getClientOriginalName(),
            'status' => Status::PROCESSING,
            'imported_by' => $importedBy,
            'started_at' => now(),
        ]);

        // A large file takes minutes. Let it finish even if the browser gives
        // up waiting, and if PHP still stops it (a time or memory limit),
        // record what was saved instead of leaving the import "processing".
        $limit = (int) config('student_import.max_seconds', 0);
        if (function_exists('set_time_limit')) {
            @set_time_limit($limit);
        }
        ignore_user_abort(true);
        $totalRows = 0;
        $successRows = [];
        $failedRows = [];
        // A shutdown function stays registered until PHP exits. Only an import
        // still running then was cut off: in a long-lived process (tests, a
        // worker) it would otherwise run after the app has shut down.
        $running = true;
        register_shutdown_function(function () use ($import, &$running, &$totalRows, &$successRows, &$failedRows): void {
            if ($running) {
                $this->recordStop($import, $totalRows, $successRows, $failedRows);
            }
        });

        try {
            $dataRows = $this->reader->dataRows($file);
            $totalRows = count($dataRows);
            $departmentNames = DB::table('system_departments')->pluck('th_name', 'id');
            $lookups = $this->references->load($curriculumId);
            $studyPlan = $this->studyPlans->fetch($studyPlanId);
            $context = [
                'system_department_id' => $systemDepartmentId,
                'curriculum_id' => $curriculumId,
                'curriculum_code' => $curriculumCode,
                'study_plan_id' => $studyPlanId,
                'study_plan_name_th' => $studyPlanNameTh,
                'is_international' => $isInternational,
            ];
            $mappedRows = array_map(
                fn (array $sourceRow): array => $this->rowMapper->attributes($sourceRow, $lookups, $context),
                $dataRows,
            );
            $timeline = [
                'current_year' => $this->currentAcademicYear($isInternational),
                'curriculum_code' => $curriculumCode,
                'curriculum' => $curriculumDetails,
                'status_names' => StudentStatus::query()->pluck('status_name', 'id')->all(),
            ];
            $existingStudents = $this->existingStudents($mappedRows);
            // The sheet row where each student code first appears in the file.
            $firstRowByCode = [];
            $firstRowByIdCard = [];
            $movedCount = 0;

            foreach ($dataRows as $index => $sourceRow) {
                $rowNumber = $index + 1;
                [$attributes, $referenceErrors] = $mappedRows[$index];
                $studentCode = $attributes['student_code'];

                // A second row for the same code would overwrite the first
                // without telling anyone, so it fails and points at the first.
                if (is_string($studentCode)) {
                    if (isset($firstRowByCode[$studentCode])) {
                        $failedRows[] = [...$sourceRow, $this->failureReason($rowNumber, [
                            __('errors.import.student_code_duplicate_in_file', ['row' => $firstRowByCode[$studentCode]]),
                        ])];

                        continue;
                    }

                    $firstRowByCode[$studentCode] = $rowNumber;
                }

                // Two students with one ID card: the first row saves it, so
                // the later row would read "already in the system" and hide
                // that the clash is within this file.
                $idCard = $attributes['student_id_card'] ?? null;

                if (is_string($idCard)) {
                    if (isset($firstRowByIdCard[$idCard])) {
                        $failedRows[] = [...$sourceRow, $this->failureReason($rowNumber, [
                            __('errors.import.student_id_card_duplicate_in_file', ['row' => $firstRowByIdCard[$idCard]]),
                        ])];

                        continue;
                    }

                    $firstRowByIdCard[$idCard] = $rowNumber;
                }

                $student = is_string($studentCode) ? $existingStudents->get($studentCode) : null;
                $validator = $this->rowMapper->validator($attributes, $student, $timeline);
                // A name that did not resolve leaves its id empty: report the
                // name once, without the validator also saying the id is required.
                $validatorErrors = array_diff_key($validator->errors()->toArray(), $referenceErrors);
                $errors = [...array_values($referenceErrors), ...array_merge([], ...array_values($validatorErrors))];

                if ($errors !== []) {
                    $failedRows[] = [...$sourceRow, $this->failureReason($rowNumber, $errors)];

                    continue;
                }

                try {
                    if ($student === null) {
                        $created = $this->saveStudent->createFromImport(
                            $validator->validated(),
                            $studyPlan,
                        );
                        $existingStudents->put($created->student_code, $created);
                        $done = __('success.import.student_row_created');
                    } else {
                        $from = $this->placement($student->system_department_id, $student->curriculum_code, $student->study_plan_name_th, $departmentNames);
                        $moved = (int) $student->system_department_id !== $systemDepartmentId
                            || (int) $student->curriculum_id !== $curriculumId
                            || (int) $student->study_plan_id !== $studyPlanId;
                        $this->saveStudent->updateFromImport(
                            $student,
                            $validator->validated(),
                            $importedBy,
                            $studyPlan,
                        );
                        $done = $moved
                            ? __('success.import.student_row_moved', [
                                'from' => $from,
                                'to' => $this->placement($systemDepartmentId, $curriculumCode, $studyPlanNameTh, $departmentNames),
                            ])
                            : __('success.import.student_row_updated');
                        $movedCount += $moved ? 1 : 0;
                    }
                    $successRows[] = [...$sourceRow, $done];
                } catch (ValidationException $exception) {
                    $failedRows[] = [
                        ...$sourceRow,
                        $this->failureReason($rowNumber, $exception->validator->errors()->all()),
                    ];
                } catch (Throwable $exception) {
                    report($exception);
                    $failedRows[] = [
                        ...$sourceRow,
                        $this->failureReason($rowNumber, [__('errors.import.student_row_save_failed')]),
                    ];
                }
            }

            $resultPath = $this->resultWriter->write($import->id, $successRows, $failedRows);
            $successCount = count($successRows);
            $failedCount = count($failedRows);

            $import->update([
                'file_result_path' => $resultPath,
                'total_count' => $successCount + $failedCount,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'status' => $this->resultStatus($successCount, $failedCount),
                'error_message' => null,
                'completed_at' => now(),
            ]);

            return [
                'import' => $import->refresh(),
                'moved_count' => $movedCount,
                'absolute_path' => Storage::disk('local')->path($resultPath),
                'download_name' => "student_import_result_{$import->id}.xlsx",
            ];
        } catch (Throwable $exception) {
            $import->update([
                'status' => Status::FAILED,
                'error_message' => $this->errorMessage($exception),
                'completed_at' => now(),
            ]);

            throw $exception;
        } finally {
            // Disarm the guard and let go of the rows it held.
            $running = false;
            $successRows = [];
            $failedRows = [];
        }
    }

    /**
     * The students already in the database for the file's codes, keyed by
     * code: one query per chunk instead of one per row.
     *
     * @param  array<int, array{0: array<string, mixed>, 1: array}>  $mappedRows
     * @return Collection<string, Student>
     */
    private function existingStudents(array $mappedRows): Collection
    {
        $codes = collect($mappedRows)
            ->map(fn (array $mapped) => $mapped[0]['student_code'] ?? null)
            ->filter(fn ($code) => is_string($code) && $code !== '')
            ->unique()
            ->values();

        return $codes
            ->chunk(1000)
            ->flatMap(fn (Collection $chunk) => Student::query()->whereIn('student_code', $chunk->all())->get())
            ->keyBy('student_code');
    }

    /**
     * The C.E. academic year of the current calendar term, the one study
     * years are counted from. Without a ready calendar it is the calendar
     * year of today, so a future entry year is still caught.
     */
    private function currentAcademicYear(bool $isInternational): int
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $calendar = $this->calendarResolver->resolve($today, $isInternational ? 'international' : 'thai');

        return $calendar['status'] === 'ready' && is_numeric($calendar['academic_year'] ?? null)
            ? (int) $calendar['academic_year']
            : $today->year;
    }

    private function resultStatus(int $successCount, int $failedCount): string
    {
        if ($failedCount === 0) {
            return Status::COMPLETED;
        }

        if ($successCount === 0) {
            return Status::FAILED;
        }

        return Status::COMPLETED_WITH_ERRORS;
    }

    /**
     * Runs when PHP stops. An import that ended normally or with an exception
     * is no longer "processing"; one still processing was cut off (a time or
     * memory limit). Record how far it got and why it stopped, so the history
     * shows what really happened.
     *
     * @param  array<int, array>  $successRows  rows saved so far
     * @param  array<int, array>  $failedRows  rows reported as failed so far
     */
    private function recordStop(DataImport $import, int $totalRows, array $successRows, array $failedRows): void
    {
        try {
            // PHP may have stopped half-way through saving a row. Undo that
            // row, or the status written below would sit in its transaction
            // and be lost with it.
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $import->refresh();

            if ($import->status !== Status::PROCESSING) {
                return;
            }

            // Laravel's own shutdown handler runs first and may raise a later
            // error while it renders, so look for the cause in the message.
            $message = (string) (error_get_last()['message'] ?? '');
            $reason = match (true) {
                str_contains($message, 'Maximum execution time') => __('errors.import.student_stopped_time_limit'),
                str_contains($message, 'Allowed memory size') => __('errors.import.student_stopped_memory_limit'),
                default => __('errors.import.student_stopped_unknown'),
            };

            $successCount = count($successRows);
            $failedCount = count($failedRows);

            // The rows finished so far, so the result file shows which were saved.
            try {
                $resultPath = $this->resultWriter->write($import->id, $successRows, $failedRows);
            } catch (Throwable $exception) {
                report($exception);
                $resultPath = null;
            }

            $import->update([
                'status' => Status::FAILED,
                'file_result_path' => $resultPath,
                'total_count' => $totalRows,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'error_message' => mb_substr(__('errors.import.student_stopped', [
                    'reason' => $reason,
                    'done' => $successCount + $failedCount,
                    'total' => $totalRows,
                    'success' => $successCount,
                    'failed' => $failedCount,
                ]), 0, 10000),
                'completed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // The database may be the reason PHP stopped; log it and stop.
            report($exception);
        }
    }

    /**
     * Where a student sits, for the result file: department, curriculum and
     * study plan.
     *
     * @param  Collection<int, string>  $departmentNames
     */
    private function placement(mixed $departmentId, mixed $curriculumCode, mixed $studyPlanName, Collection $departmentNames): string
    {
        return __('success.import.student_placement', [
            'department' => $departmentNames->get((int) $departmentId, '-'),
            'curriculum' => (string) ($curriculumCode ?: '-'),
            'study_plan' => (string) ($studyPlanName ?: '-'),
        ]);
    }

    private function failureReason(int $rowNumber, array $errors): string
    {
        $errors = array_values(array_unique(array_filter($errors)));

        return __('errors.import.student_row_failed', [
            'row' => $rowNumber,
            'errors' => implode('; ', $errors),
        ]);
    }

    private function errorMessage(Throwable $exception): string
    {
        $messages = $exception instanceof ValidationException
            ? $exception->validator->errors()->all()
            : [UserMessage::from($exception, __('errors.import.student_failed'))];
        $message = implode('; ', array_values(array_unique(array_filter($messages))));

        return mb_substr($message !== '' ? $message : __('errors.import.student_failed'), 0, 10000);
    }
}
