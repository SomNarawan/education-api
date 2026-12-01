<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Console\Command;

/**
 * Renames the per-student JSON files from {student_code}.json to
 * {student_id}.json. Safe to run again: files already named by id are left
 * alone, and an existing target is never overwritten.
 *
 * A file whose name matches no student (deleted for good, or left behind by
 * an old code change) is an orphan. Orphans are only listed unless
 * --prune-orphans is given, because one of them may still hold the grades of
 * a student whose code was changed; rename that one by hand instead.
 */
class MigrateStudentJsonFiles extends Command
{
    protected $signature = 'students:migrate-json-files
        {--dry-run : List what would change without touching any file}
        {--prune-orphans : Delete files that belong to no student}';

    protected $description = 'Rename per-student JSON files from student code to student id';

    public function handle(LocalJsonFileStore $jsonFiles): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prune = (bool) $this->option('prune-orphans');
        $disk = $jsonFiles->disk();

        // Soft-deleted students keep their files, so a restore finds them.
        $students = Student::withTrashed()->get(['id', 'student_code']);
        $idsByCode = [];

        foreach ($students as $student) {
            $code = trim((string) $student->student_code);

            if ($code !== '') {
                $idsByCode[$code] = (int) $student->id;
            }
        }

        $knownIds = array_flip($students->map(fn (Student $student): string => (string) $student->id)->all());
        $renamed = [];
        $conflicts = [];
        $orphans = [];

        foreach ($this->studentFiles($jsonFiles) as [$path, $key, $suffix]) {
            $directory = dirname($path);

            if (isset($idsByCode[$key])) {
                $target = "{$directory}/{$idsByCode[$key]}{$suffix}.json";

                if ($target === $path) {
                    continue;
                }

                if ($disk->exists($target)) {
                    $conflicts[] = [$path, $target];

                    continue;
                }

                if (! $dryRun) {
                    $disk->move($path, $target);
                }

                $renamed[] = [$path, $target];

                continue;
            }

            if (isset($knownIds[$key])) {
                continue;
            }

            $orphans[] = $path;
        }

        if ($prune && ! $dryRun && $orphans !== []) {
            $disk->delete($orphans);
        }

        $this->report($renamed, $conflicts, $orphans, $dryRun, $prune);

        return $conflicts === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Each student file as [path, name before the suffix, suffix]; the suffix
     * is "_{n}" for group graphs and empty otherwise.
     *
     * @return iterable<array{0: string, 1: string, 2: string}>
     */
    private function studentFiles(LocalJsonFileStore $jsonFiles): iterable
    {
        foreach (StudentDataPaths::FIXED_DIRECTORIES as $directory) {
            foreach ($jsonFiles->files($directory) as $path) {
                if (preg_match('/^([^\/_]+)\.json$/', basename($path), $matches) === 1) {
                    yield [$path, $matches[1], ''];
                }
            }
        }

        foreach ($jsonFiles->files(StudentDataPaths::GRAPH_BY_GROUP_DIRECTORY) as $path) {
            if (preg_match('/^(.+)(_\d+)\.json$/', basename($path), $matches) === 1) {
                yield [$path, $matches[1], $matches[2]];
            }
        }
    }

    private function report(array $renamed, array $conflicts, array $orphans, bool $dryRun, bool $prune): void
    {
        $prefix = $dryRun ? '[dry-run] ' : '';

        foreach ($renamed as [$from, $to]) {
            $this->line("{$prefix}rename {$from} -> {$to}");
        }

        foreach ($conflicts as [$from, $to]) {
            $this->warn("conflict {$from}: {$to} already exists, skipped");
        }

        foreach ($orphans as $path) {
            $action = $prune ? ($dryRun ? 'would delete' : 'deleted') : 'orphan';
            $this->warn("{$prefix}{$action} {$path}");
        }

        $this->info(sprintf(
            '%s%d renamed, %d conflicts, %d orphans%s',
            $prefix,
            count($renamed),
            count($conflicts),
            count($orphans),
            $prune && ! $dryRun ? ' (deleted)' : '',
        ));
    }
}
