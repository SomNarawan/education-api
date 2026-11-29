<?php

namespace App\Services\Grades;

use App\Models\Student;
use App\Services\Grades\Generation\CourseAllocator;
use App\Services\Grades\Generation\EnrollmentRecordBuilder;
use App\Services\Grades\Generation\GradeAttemptStore;
use App\Services\Grades\Generation\GradeGraphBuilder;
use App\Services\Grades\Generation\PlanSlots;
use App\Services\Grades\Generation\StudyYearResolver;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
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
    ) {}

    // Each entry point reads, merges and rewrites several files of one
    // student. The lock keeps two imports or resets of the same student
    // from interleaving and leaving the files out of step.

    /**
     * Adds newly imported attempts to the stored ones and regenerates.
     */
    public function generate(
        string $studentCode,
        array $newAttempts,
        array $planResponse,
        int $studyPlanId,
        ?int $importId = null,
    ): void {
        $this->locked($studentCode, function () use ($studentCode, $newAttempts, $planResponse, $studyPlanId, $importId): void {
            [$planRows, $totalCredits] = $this->studyPlanPayload
                ->coursesAndTotalCredits($planResponse, $studyPlanId);
            $newAttempts = PlanSlots::withPlanCredits($newAttempts, $planRows);
            $attempts = $this->attemptStore->merge($studentCode, $newAttempts);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $this->writeGeneratedData($studentCode, $attempts, $planRows, $totalCredits, $importId);
        });
    }

    /**
     * Regenerates from the stored attempts, e.g. after the study plan changed.
     * False when the student has no stored attempts.
     */
    public function recalculate(string $studentCode, array $planResponse, int $studyPlanId): bool
    {
        return $this->locked($studentCode, function () use ($studentCode, $planResponse, $studyPlanId): bool {
            $attempts = $this->attemptStore->attempts($studentCode);

            if ($attempts === null) {
                return false;
            }

            [$planRows, $totalCredits] = $this->studyPlanPayload
                ->coursesAndTotalCredits($planResponse, $studyPlanId);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $this->writeGeneratedData($studentCode, $attempts, $planRows, $totalCredits);

            return true;
        });
    }

    /**
     * Writes the plan as an enrollment list with no grades, for a student
     * who has none imported yet.
     */
    public function initializeEnrollments(string $studentCode, array $planResponse, int $studyPlanId): void
    {
        $this->locked($studentCode, function () use ($studentCode, $planResponse, $studyPlanId): void {
            [$planRows] = $this->studyPlanPayload
                ->coursesAndTotalCredits($planResponse, $studyPlanId);
            $enrollments = $this->records->enrollments(PlanSlots::fromPlanRows($planRows), [], []);

            $this->jsonFiles->write(
                StudentDataPaths::enrollments($studentCode),
                $this->records->sort($enrollments),
            );
        });
    }

    /**
     * Deletes every generated file and zeroes the totals. Returns the number
     * of attempts removed, or null when there were none stored.
     */
    public function resetAll(string $studentCode): ?int
    {
        return $this->locked($studentCode, function () use ($studentCode): ?int {
            $attempts = $this->attemptStore->attempts($studentCode);

            if ($attempts === null) {
                return null;
            }

            $this->deleteGeneratedData($studentCode);
            $this->updateStudentAcademicSummary($studentCode, $this->emptyAcademicSummary());

            return count($attempts);
        });
    }

    /**
     * Removes the attempts of one study year and semester and regenerates.
     * Returns the number removed, or null when there were none stored.
     */
    public function resetSemester(
        string $studentCode,
        int $studyYear,
        int $semester,
        array $planResponse,
        int $studyPlanId,
    ): ?int {
        return $this->locked($studentCode, function () use ($studentCode, $studyYear, $semester, $planResponse, $studyPlanId): ?int {
            $attempts = $this->attemptStore->attempts($studentCode);

            if ($attempts === null) {
                return null;
            }

            if ($attempts === []) {
                return 0;
            }

            [$planRows, $totalCredits] = $this->studyPlanPayload
                ->coursesAndTotalCredits($planResponse, $studyPlanId);
            $attempts = PlanSlots::withPlanCredits($attempts, $planRows, true);
            $attempts = $this->studyYears->withStudyYears($studentCode, $attempts, $planRows);
            $remainingAttempts = array_values(array_filter(
                $attempts,
                fn (array $attempt): bool => (int) $attempt['study_year'] !== $studyYear
                    || (int) ($attempt['semester_order'] ?? 0) !== $semester,
            ));
            $resetCount = count($attempts) - count($remainingAttempts);

            if ($resetCount === 0) {
                return 0;
            }

            if ($remainingAttempts === []) {
                $this->deleteGeneratedData($studentCode);
                $this->updateStudentAcademicSummary($studentCode, $this->emptyAcademicSummary());

                return $resetCount;
            }

            $this->writeGeneratedData($studentCode, $remainingAttempts, $planRows, $totalCredits);

            return $resetCount;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function locked(string $studentCode, Closure $callback): mixed
    {
        return Cache::lock(StudentDataPaths::lockName($studentCode), 120)->block(60, $callback);
    }

    private function writeGeneratedData(
        string $studentCode,
        array $attempts,
        array $planRows,
        float $totalCredits,
        ?int $sourceImportId = null,
    ): void {
        $sourceImportId ??= $this->attemptStore->sourceImportId($studentCode);
        $attempts = $this->attemptStore->withoutSourceImportIds($attempts);
        $attempts = $this->studyYears->withStudyYears($studentCode, $attempts, $planRows);
        $this->attemptStore->write($studentCode, $sourceImportId, $attempts);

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

        $this->jsonFiles->write(StudentDataPaths::enrollments($studentCode), $enrollments);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsNotPass($studentCode), $notPass);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsPass($studentCode), $passedAfterFailure);
        $this->jsonFiles->write(StudentDataPaths::enrollmentsOver($studentCode), $overRecords);

        $this->jsonFiles->write(StudentDataPaths::graphByCredit($studentCode), $this->graphs->byCredit(
            $assigned,
            $over,
            $totalCredits,
            $academicSummary['passed_credits'],
            $academicSummary['overed_credits'],
        ));
        $this->jsonFiles->write(StudentDataPaths::graphBySemester($studentCode), $semesterGraph);
        $this->writeGroupGraphs($studentCode, $this->graphs->byGroup($slots, $assigned, $over));

        $this->updateStudentAcademicSummary($studentCode, $academicSummary);
    }

    /**
     * Writes one file per group graph and removes files left from a run that
     * had more groups.
     */
    private function writeGroupGraphs(string $studentCode, array $groupGraphs): void
    {
        $groupFiles = [];

        foreach ($groupGraphs as $index => $graph) {
            $path = StudentDataPaths::graphByGroup($studentCode, $index + 1);
            $groupFiles[] = $path;
            $this->jsonFiles->write($path, $graph);
        }

        foreach ($this->jsonFiles->files(StudentDataPaths::GRAPH_BY_GROUP_DIRECTORY) as $path) {
            if (StudentDataPaths::isGraphByGroupOf($path, $studentCode)
                && ! in_array($path, $groupFiles, true)) {
                $this->jsonFiles->delete($path);
            }
        }
    }

    private function deleteGeneratedData(string $studentCode): void
    {
        $this->jsonFiles->delete(StudentDataPaths::fixedFiles($studentCode));

        foreach ($this->jsonFiles->files(StudentDataPaths::GRAPH_BY_GROUP_DIRECTORY) as $path) {
            if (StudentDataPaths::isGraphByGroupOf($path, $studentCode)) {
                $this->jsonFiles->delete($path);
            }
        }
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

    private function updateStudentAcademicSummary(string $studentCode, array $summary): void
    {
        Student::query()
            ->where('student_code', $studentCode)
            ->update($summary);
    }
}
