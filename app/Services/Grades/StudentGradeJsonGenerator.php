<?php

namespace App\Services\Grades;

use App\Models\Student;
use App\Services\Grades\Generation\CourseAllocator;
use App\Services\Grades\Generation\EnrollmentRecordBuilder;
use App\Services\Grades\Generation\GradeAttemptStore;
use App\Services\Grades\Generation\GradeGraphBuilder;
use App\Services\Grades\Generation\GradeValues;
use App\Services\Grades\Generation\PlanSlots;
use App\Services\Grades\Generation\StudyYearResolver;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use App\Services\StudyPlans\StudentStudyPlanStore;
use App\Services\StudyPlans\StudyPlanPayload;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Turns a student's imported grade attempts into the per-student JSON files
 * the web app reads (enrollments, pass/fail lists, graphs) and the GPA and
 * credit totals on the student row.
 *
 * The steps live in Generation/: attempt storage, study years, fitting
 * courses into the study plan, the enrollment rows and the graphs.
 */
class StudentGradeJsonGenerator
{
    public function __construct(
        private readonly StudentCreditSummaryCalculator $creditSummaryCalculator,
        private readonly StudyPlanPayload $studyPlanPayload,
        private readonly LocalJsonFileStore $jsonFiles,
        private readonly GradeAttemptStore $attemptStore,
        private readonly StudyYearResolver $studyYears,
        private readonly CourseAllocator $allocator,
        private readonly EnrollmentRecordBuilder $records,
        private readonly GradeGraphBuilder $graphs,
        private readonly StudentStudyPlanStore $studyPlans,
    ) {}

    // Each entry point reads, merges and rewrites several files of one
    // student. The lock keeps two imports or resets of the same student
    // from interleaving and leaving the files out of step.

    /**
     * Adds newly imported attempts to the stored ones and regenerates.
     */
    public function generate(
        int $studentId,
        array $newAttempts,
        array $planResponse,
        int $studyPlanId,
        ?int $importId = null,
    ): void {
        $this->locked($studentId, function () use ($studentId, $newAttempts, $planResponse, $studyPlanId, $importId): void {
            [$planRows, $totalCredits] = $this->planRows($planResponse, $studyPlanId);
            $newAttempts = PlanSlots::withPlanCredits($newAttempts, $planRows);
            $attempts = $this->attemptStore->merge($studentId, $newAttempts);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $this->writeGeneratedData($studentId, $attempts, $planRows, $totalCredits, $importId);
        });
    }

    /**
     * Regenerates from the stored attempts, e.g. after the study plan changed.
     * False when the student has no stored attempts.
     */
    public function recalculate(int $studentId, array $planResponse, int $studyPlanId): bool
    {
        return $this->locked($studentId, function () use ($studentId, $planResponse, $studyPlanId): bool {
            $attempts = $this->attemptStore->attempts($studentId);

            if ($attempts === null) {
                return false;
            }

            [$planRows, $totalCredits] = $this->planRows($planResponse, $studyPlanId);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $this->writeGeneratedData($studentId, $attempts, $planRows, $totalCredits);

            return true;
        });
    }

    /**
     * Writes the plan as an enrollment list with no grades, for a student
     * who has none imported yet.
     */
    public function initializeEnrollments(int $studentId, array $planResponse, int $studyPlanId): void
    {
        $this->locked($studentId, function () use ($studentId, $planResponse, $studyPlanId): void {
            [$planRows] = $this->planRows($planResponse, $studyPlanId);
            $enrollments = $this->records->enrollments(PlanSlots::fromPlanRows($planRows), [], []);

            $this->jsonFiles->write(
                StudentDataPaths::enrollments($studentId),
                $this->records->sort($enrollments),
            );
        });
    }

    /**
     * Deletes every generated file and zeroes the totals. Returns the number
     * of attempts removed, or null when there were none stored.
     */
    public function resetAll(int $studentId): ?int
    {
        return $this->locked($studentId, function () use ($studentId): ?int {
            $attempts = $this->attemptStore->attempts($studentId);

            if ($attempts === null) {
                return null;
            }

            $this->deleteGeneratedData($studentId);
            $this->updateStudentAcademicSummary($studentId, $this->emptyAcademicSummary());

            return count($attempts);
        });
    }

    /**
     * Removes the attempts of one study year and semester and regenerates.
     * Returns the number removed, or null when there were none stored.
     */
    public function resetSemester(
        int $studentId,
        int $studyYear,
        int $semester,
        array $planResponse,
        int $studyPlanId,
    ): ?int {
        return $this->removeAttempts(
            $studentId,
            fn (array $attempt): bool => (int) $attempt['study_year'] === $studyYear
                && (int) ($attempt['semester_order'] ?? 0) === $semester,
            $planResponse,
            $studyPlanId,
        );
    }

    /**
     * Removes one course's attempt in one term and regenerates, e.g. a grade
     * imported for a course the student never took. Attempts of the same
     * course in other terms stay. Returns the number removed, or null when
     * there were none stored.
     */
    public function resetCourse(
        int $studentId,
        string $courseCode,
        int $academicYear,
        int $semester,
        array $planResponse,
        int $studyPlanId,
    ): ?int {
        $courseCode = GradeValues::normalizeCode($courseCode);

        return $this->removeAttempts(
            $studentId,
            fn (array $attempt): bool => GradeValues::normalizeCode($attempt['course_code'] ?? '') === $courseCode
                && (int) ($attempt['academic_year'] ?? 0) === $academicYear
                && (int) ($attempt['semester_order'] ?? 0) === $semester,
            $planResponse,
            $studyPlanId,
        );
    }

    /**
     * Removes the stored attempts $remove picks and regenerates. $remove sees
     * each attempt with its study_year. Returns the number removed, or null
     * when there were none stored.
     *
     * @param  Closure(array): bool  $remove
     */
    public function removeAttempts(
        int $studentId,
        Closure $remove,
        array $planResponse,
        int $studyPlanId,
    ): ?int {
        return $this->locked($studentId, function () use ($studentId, $remove, $planResponse, $studyPlanId): ?int {
            $attempts = $this->attemptStore->attempts($studentId);

            if ($attempts === null) {
                return null;
            }

            if ($attempts === []) {
                return 0;
            }

            [$planRows, $totalCredits] = $this->planRows($planResponse, $studyPlanId);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $attempts = $this->studyYears->withStudyYears($studentId, $attempts, $planRows);
            $remainingAttempts = array_values(array_filter(
                $attempts,
                fn (array $attempt): bool => ! $remove($attempt),
            ));
            $removedCount = count($attempts) - count($remainingAttempts);

            if ($removedCount === 0) {
                return 0;
            }

            if ($remainingAttempts === []) {
                $this->deleteGeneratedData($studentId);
                $this->updateStudentAcademicSummary($studentId, $this->emptyAcademicSummary());

                return $removedCount;
            }

            $this->writeGeneratedData($studentId, $remainingAttempts, $planRows, $totalCredits);

            return $removedCount;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function locked(int $studentId, Closure $callback): mixed
    {
        return Cache::lock(StudentDataPaths::lockName($studentId), 120)->block(60, $callback);
    }

    /**
     * The plan's rows and total credits. A row of a requirement counted in
     * hours carries credit_unit "hours", so its value is not read as credits.
     *
     * @return array{0: array<int, array>, 1: float}
     */
    private function planRows(array $planResponse, int $studyPlanId): array
    {
        [$planRows, $totalCredits] = $this->studyPlanPayload->coursesAndTotalCredits($planResponse, $studyPlanId);
        $hourNodeIds = $this->studyPlans->hourRequirementNodeIds($studyPlanId);

        return [PlanSlots::withCreditUnits($planRows, $hourNodeIds), $totalCredits];
    }

    private function writeGeneratedData(
        int $studentId,
        array $attempts,
        array $planRows,
        float $totalCredits,
        ?int $sourceImportId = null,
    ): void {
        $sourceImportId ??= $this->attemptStore->sourceImportId($studentId);
        $attempts = $this->attemptStore->withoutSourceImportIds($attempts);
        $attempts = $this->studyYears->withStudyYears($studentId, $attempts, $planRows);
        $this->attemptStore->write($studentId, $sourceImportId, $attempts);

        $aggregates = $this->allocator->aggregate($attempts);
        [$slots, $assigned, $over] = $this->allocator->allocate(PlanSlots::fromPlanRows($planRows), $aggregates);

        $enrollments = $this->records->sort($this->records->enrollments($slots, $assigned, $over));
        $notPass = $this->records->sort(
            $this->records->notPass($slots, $assigned, $this->records->latestPeriod($attempts)),
        );
        $passedAfterFailure = $this->records->sort($this->records->passedAfterFailure($aggregates, $assigned));
        $overRecords = $this->records->sort($this->records->overRecords($over));

        $semesterGraph = $this->graphs->bySemester($attempts, $assigned, $over);
        $academicSummary = $this->academicSummary(
            array_column($assigned, 'aggregate'),
            array_column($over, 'aggregate'),
            $semesterGraph,
        );

        $this->jsonFiles->write(StudentDataPaths::enrollments($studentId), $enrollments);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsNotPass($studentId), $notPass);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsPass($studentId), $passedAfterFailure);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsOver($studentId), $overRecords);

        $this->jsonFiles->write(StudentDataPaths::graphByCredit($studentId), $this->graphs->byCredit(
            $assigned,
            $over,
            $totalCredits,
            $academicSummary['passed_credits'],
            $academicSummary['overed_credits'],
        ));
        $this->jsonFiles->write(StudentDataPaths::graphBySemester($studentId), $semesterGraph);
        $this->writeGroupGraphs($studentId, $this->graphs->byGroup($slots, $assigned, $over));

        $this->updateStudentAcademicSummary($studentId, $academicSummary);
    }

    /**
     * Writes one file per group graph and removes files left from a run that
     * had more groups.
     */
    private function writeGroupGraphs(int $studentId, array $groupGraphs): void
    {
        foreach (array_values($groupGraphs) as $index => $graph) {
            $this->jsonFiles->write(StudentDataPaths::graphByGroup($studentId, $index + 1), $graph);
        }

        // Files left from a plan that had more groups.
        $this->jsonFiles->delete(
            StudentDataPaths::graphByGroupFiles($this->jsonFiles, $studentId, count($groupGraphs) + 1),
        );
    }

    private function deleteGeneratedData(int $studentId): void
    {
        $this->jsonFiles->delete([
            ...StudentDataPaths::fixedFiles($studentId),
            ...StudentDataPaths::graphByGroupFiles($this->jsonFiles, $studentId),
        ]);
    }

    private function academicSummary(
        array $assignedAggregates,
        array $overAggregates,
        array $semesterGraph,
    ): array {
        $latestSemester = $semesterGraph[array_key_last($semesterGraph)] ?? [];

        return [
            'gpa' => (float) ($latestSemester['gpa'] ?? 0),
            'gpax' => (float) ($latestSemester['gpax'] ?? 0),
            ...$this->creditSummaryCalculator->calculate(
                $assignedAggregates,
                $overAggregates,
            ),
        ];
    }

    private function emptyAcademicSummary(): array
    {
        return [
            'gpa' => 0,
            'gpax' => 0,
            'passed_credits' => 0,
            'not_passed_credits' => 0,
            'overed_credits' => 0,
        ];
    }

    private function updateStudentAcademicSummary(int $studentId, array $summary): void
    {
        Student::query()
            ->whereKey($studentId)
            ->update($summary);
    }
}
