<?php

namespace App\Services\StudentAcademicPeriods;

use App\Helpers\UserMessage;
use App\Models\Student;
use App\Models\StudentAcademicPeriodSync;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class StudentAcademicPeriodSynchronizer
{
    private const FAILED_STUDENTS_SHOWN = 20;

    public function __construct(
        private readonly StudentAcademicPeriodPreviewService $previewService,
        private readonly EligibleStudentQuery $students,
        private readonly AcademicStandingCalculator $standingCalculator,
    ) {}

    public function sync(CarbonImmutable $referenceDate, string $actor): Collection
    {
        $preview = $this->previewService->preview($referenceDate);
        $outcomes = collect($preview['groups'])
            ->map(fn (array $group): array => $this->syncGroup(
                $referenceDate,
                $actor,
                $group,
            ));
        $exceptions = $outcomes->pluck('exception')->filter()->values();

        // The caller reports the one it gets; the history only says that the
        // other failed, so its cause is logged here.
        $exceptions->skip(1)->each(fn (Throwable $exception) => report($exception));

        if ($exceptions->isNotEmpty()) {
            throw $exceptions->first();
        }

        return new Collection($outcomes->pluck('history')->all());
    }

    private function syncGroup(
        CarbonImmutable $referenceDate,
        string $actor,
        array $group,
    ): array {
        $history = StudentAcademicPeriodSync::query()->create([
            'reference_date' => $referenceDate->toDateString(),
            'is_international' => $group['is_international'],
            'academic_year' => $group['academic_year'],
            'term_code' => $group['term_code'],
            'term_name_th' => $group['term_name_th'],
            'total_students' => $group['total_students'],
            'updated_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'status' => 'running',
            'error_message' => null,
            'created_by' => $actor,
            'updated_by' => $actor,
        ]);

        if ($group['total_students'] === 0) {
            $history->update([
                'status' => 'success',
                'updated_by' => $actor,
            ]);

            return $this->outcome($history->refresh());
        }

        if ($group['calendar_status'] !== 'ready') {
            $history->update([
                'failed_count' => $group['total_students'],
                'status' => 'failed',
                'error_message' => $group['calendar_message'],
                'updated_by' => $actor,
            ]);

            return $this->outcome($history->refresh());
        }

        try {
            $counts = $this->updateStudents($group);
            $status = $counts['failed'] > 0
                ? ($counts['updated'] > 0 || $counts['skipped'] > 0 ? 'partial' : 'failed')
                : 'success';

            $history->update([
                'updated_count' => $counts['updated'],
                'skipped_count' => $counts['skipped'],
                'failed_count' => $counts['failed'],
                'status' => $status,
                'updated_by' => $actor,
                'error_message' => $this->invalidEntryYearMessage($counts['failed_students']),
            ]);
        } catch (Throwable $exception) {
            $history->update([
                'failed_count' => $group['total_students'],
                'status' => 'failed',
                'error_message' => UserMessage::from($exception, __('errors.sync.unexpected')),
                'updated_by' => $actor,
            ]);

            return $this->outcome($history->refresh(), $exception);
        }

        return $this->outcome($history->refresh());
    }

    /**
     * Names the students whose entry year gives no study year (0 or after
     * the academic year), the first 20 of them.
     *
     * @param  list<string>  $students
     */
    private function invalidEntryYearMessage(array $students): ?string
    {
        if ($students === []) {
            return null;
        }

        $shown = array_slice($students, 0, self::FAILED_STUDENTS_SHOWN);
        $more = count($students) - count($shown);

        return __($more > 0 ? 'errors.sync.entry_year_invalid_more' : 'errors.sync.entry_year_invalid', [
            'count' => count($students),
            'students' => implode(', ', $shown),
            'more' => $more,
        ]);
    }

    private function describeEntryYear(Student $student): string
    {
        $entryYear = (int) $student->entry_year;

        return $entryYear > 0
            ? __('errors.sync.student_entry_year', ['student_code' => $student->student_code, 'entry_year' => $entryYear + 543])
            : __('errors.sync.student_entry_year_missing', ['student_code' => $student->student_code]);
    }

    private function outcome(
        StudentAcademicPeriodSync $history,
        ?Throwable $exception = null,
    ): array {
        return compact('history', 'exception');
    }

    private function updateStudents(array $group): array
    {
        return DB::transaction(function () use ($group): array {
            $counts = ['updated' => 0, 'skipped' => 0, 'failed' => 0, 'failed_students' => []];

            $this->students->builder($group['is_international'])
                ->orderBy('id')
                ->chunkById(500, function (Collection $students) use (&$counts, $group): void {
                    foreach ($students as $student) {
                        $studyYear = $this->standingCalculator->studyYear(
                            (int) $group['academic_year'],
                            (int) $student->entry_year,
                        );
                        if ($studyYear === null) {
                            $counts['failed']++;
                            $counts['failed_students'][] = $this->describeEntryYear($student);

                            continue;
                        }

                        $student->fill([
                            'study_year' => $studyYear,
                            'study_semester' => $group['study_semester'],
                            'study_period' => $this->standingCalculator->studyPeriod(
                                $studyYear,
                                (int) $group['study_semester'],
                            ),
                        ]);
                        if (! $student->isDirty(['study_year', 'study_semester', 'study_period'])) {
                            $counts['skipped']++;

                            continue;
                        }

                        $student->save();
                        $counts['updated']++;
                    }
                });

            return $counts;
        });
    }
}
