<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\Grades\StudentGradeJsonGenerator;
use App\Services\Grades\StudentGradePlanResolver;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Console\Command;
use Throwable;

/**
 * Regenerates the grade files of every student with stored grades from the
 * stored attempts and the study plan. Run it once after a release that
 * changes what the generated files hold; the attempts themselves are kept.
 */
class RecalculateGrades extends Command
{
    protected $signature = 'grades:recalculate
        {--student=* : Only these student codes}';

    protected $description = 'Regenerate the grade files of students with stored grades';

    public function handle(
        LocalJsonFileStore $jsonFiles,
        StudentGradePlanResolver $planResolver,
        StudentGradeJsonGenerator $generator,
    ): int {
        $codes = array_filter(array_map('trim', (array) $this->option('student')));
        $directory = dirname(StudentDataPaths::gradeAttempts(0));
        $studentIds = collect($jsonFiles->disk()->files($directory))
            ->map(fn (string $path): string => basename($path, '.json'))
            ->filter(fn (string $name): bool => ctype_digit($name))
            ->map(fn (string $name): int => (int) $name)
            ->sort()
            ->values();
        $updated = 0;
        $failed = [];

        foreach ($studentIds as $studentId) {
            $student = Student::query()->find(
                $studentId,
                ['id', 'student_code', 'entry_year', 'is_international', 'curriculum_id', 'study_plan_id'],
            );

            if ($student === null || ($codes !== [] && ! in_array((string) $student->student_code, $codes, true))) {
                continue;
            }

            try {
                $plan = $planResolver->resolve($student, (int) $student->curriculum_id);

                if ($generator->recalculate($studentId, $plan['courses'], $plan['study_plan_id'])) {
                    $updated++;
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = "{$student->student_code}: {$exception->getMessage()}";
            }
        }

        $this->info('คำนวณใหม่แล้ว '.number_format($updated).' คน');

        foreach ($failed as $line) {
            $this->error("ไม่สำเร็จ {$line}");
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
