<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\Grades\Generation\GradeAttemptStore;
use App\Services\Grades\Generation\StudyYearResolver;
use App\Services\Grades\GradeImportPeriodCheck;
use App\Services\Grades\StudentGradeJsonGenerator;
use App\Services\Grades\StudentGradePlanResolver;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings grades imported before the grade import checked terms into line
 * with it. Importing the file again cannot: it only adds and replaces, so a
 * term the import now rejects stays stored and counted in GPAX.
 *
 * Lists, per student, the stored attempts of a term the student cannot have
 * studied (before entry, or one the calendar has not reached) and attempts
 * whose study year was counted from the curriculum's first year. With
 * --apply it removes the first and regenerates the student's grades.
 */
class FixImportedGradeTerms extends Command
{
    protected $signature = 'grades:fix-imported-terms
        {--apply : Remove the listed attempts and regenerate; without it nothing changes}';

    protected $description = 'List (or with --apply fix) stored grades of terms a student cannot have studied';

    public function handle(
        LocalJsonFileStore $jsonFiles,
        GradeAttemptStore $attemptStore,
        GradeImportPeriodCheck $periodCheck,
        StudyYearResolver $studyYears,
        StudentGradePlanResolver $planResolver,
        StudentGradeJsonGenerator $generator,
    ): int {
        $apply = (bool) $this->option('apply');
        $directory = dirname(StudentDataPaths::gradeAttempts(0));
        $studentIds = collect($jsonFiles->disk()->files($directory))
            ->map(fn (string $path): string => basename($path, '.json'))
            ->filter(fn (string $name): bool => ctype_digit($name))
            ->map(fn (string $name): int => (int) $name)
            ->sort()
            ->values();
        $rows = [];
        $errors = 0;

        foreach ($studentIds as $studentId) {
            $student = Student::query()->find(
                $studentId,
                ['id', 'student_code', 'entry_year', 'is_international', 'curriculum_id', 'study_plan_id'],
            );
            $attempts = $attemptStore->attempts($studentId) ?? [];

            if ($student === null || $attempts === []) {
                continue;
            }

            $reasons = [];

            foreach ($attempts as $attempt) {
                $reason = $periodCheck->reason($student, $attempt);

                if ($reason !== null) {
                    $reasons[] = "{$attempt['course_code']}: {$reason}";
                }
            }

            $entryYear = $studyYears->studentEntryYear($student->entry_year, (string) $student->student_code);
            $wrongYears = $entryYear === null ? 0 : count(array_filter(
                $attempts,
                fn (array $attempt): bool => (int) ($attempt['study_year'] ?? 0)
                    !== max(1, (int) $attempt['academic_year'] - $entryYear + 1),
            ));

            if ($reasons === [] && $wrongYears === 0) {
                continue;
            }

            $result = $apply ? 'แก้แล้ว' : 'ยังไม่แก้ (ใส่ --apply เพื่อแก้)';

            if ($apply) {
                try {
                    $plan = $planResolver->resolve($student, (int) $student->curriculum_id);
                    $generator->removeAttempts(
                        $studentId,
                        fn (array $attempt): bool => $periodCheck->reason($student, $attempt) !== null,
                        $plan['courses'],
                        $plan['study_plan_id'],
                    );
                    // Nothing removed still regenerates nothing; recount the years.
                    $generator->recalculate($studentId, $plan['courses'], $plan['study_plan_id']);
                } catch (Throwable $exception) {
                    report($exception);
                    $errors++;
                    $result = 'แก้ไม่สำเร็จ: '.$exception->getMessage();
                }
            }

            $rows[] = [
                $student->student_code,
                $entryYear === null ? '-' : $entryYear + 543,
                count($reasons),
                implode("\n", $reasons) ?: '-',
                $wrongYears,
                $result,
            ];
        }

        if ($rows === []) {
            $this->info('ไม่พบเกรดที่ต้องแก้');

            return self::SUCCESS;
        }

        $this->table(
            ['รหัสนิสิต', 'ปีเข้า', 'เกรดที่ต้องลบ', 'เหตุผล', 'ชั้นปีไม่ตรง', 'ผล'],
            $rows,
        );
        $this->line(count($rows).' คน');

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
