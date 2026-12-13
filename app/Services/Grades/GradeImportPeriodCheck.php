<?php

namespace App\Services\Grades;

use App\Constants\StudySemester;
use App\Models\Student;
use App\Services\AcademicCalendars\AcademicCalendarPeriodResolver;
use App\Services\Grades\Generation\StudyYearResolver;
use Carbon\CarbonImmutable;

/**
 * Rejects a grade row whose term the student cannot have studied: one before
 * the student's entry year, or one the academic calendar has not reached.
 */
class GradeImportPeriodCheck
{
    /** @var array<string, array{0: int, 1: ?int}> current term per calendar */
    private array $currentTerms = [];

    public function __construct(
        private readonly AcademicCalendarPeriodResolver $calendarResolver,
        private readonly StudyYearResolver $studyYears,
    ) {}

    /**
     * Why the row cannot be imported for the student, or null when it can.
     * Years are C.E. in the row and shown B.E. in the reason.
     */
    public function reason(Student $student, array $row): ?string
    {
        $year = (int) $row['academic_year'];
        $semester = (int) $row['semester_order'];
        $entryYear = $this->studyYears->studentEntryYear(
            $student->entry_year,
            (string) $student->student_code,
        );

        if ($entryYear !== null && $year < $entryYear) {
            return __('errors.import.grade_before_entry', [
                'year' => $year + 543,
                'entry_year' => $entryYear + 543,
            ]);
        }

        [$currentYear, $currentSemester] = $this->currentTerm((bool) $student->is_international);

        if ($currentSemester === null) {
            return $year > $currentYear
                ? __('errors.import.grade_future_year', [
                    'year' => $year + 543,
                    'current_year' => $currentYear + 543,
                ])
                : null;
        }

        if ([$year, $semester] > [$currentYear, $currentSemester]) {
            return __('errors.import.grade_future_term', [
                'term' => StudySemester::nameTh($semester).' '.($year + 543),
                'current_term' => StudySemester::nameTh($currentSemester).' '.($currentYear + 543),
            ]);
        }

        return null;
    }

    /**
     * The C.E. year and semester of the current calendar term. Without a
     * ready calendar only the year is known: the calendar year of today.
     *
     * @return array{0: int, 1: ?int}
     */
    private function currentTerm(bool $isInternational): array
    {
        $key = $isInternational ? 'international' : 'thai';

        if (! isset($this->currentTerms[$key])) {
            $today = CarbonImmutable::today(config('app.timezone'));
            $calendar = $this->calendarResolver->resolve($today, $key);

            $this->currentTerms[$key] = $calendar['status'] === 'ready'
                && is_numeric($calendar['academic_year'] ?? null)
                && is_int($calendar['study_semester'] ?? null)
                    ? [(int) $calendar['academic_year'], $calendar['study_semester']]
                    : [$today->year, null];
        }

        return $this->currentTerms[$key];
    }
}
