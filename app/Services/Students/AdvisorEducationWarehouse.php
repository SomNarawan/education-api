<?php

namespace App\Services\Students;

use App\Jobs\SyncAdvisorWarehouse;
use App\Models\Student;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AdvisorEducationWarehouse
{
    private const STATE = 'advisor_education_sync';

    private const STUDENTS = 'advisor_education_students';

    public function configured(): bool
    {
        return DB::connection('advisor_dw')->getSchemaBuilder()->hasTable(self::STATE);
    }

    public function hasSnapshot(): bool
    {
        if (trim((string) config('advisor_warehouse.sync_url')) !== '' && trim((string) config('advisor_warehouse.sync_token')) !== '') {
            return false;
        }

        return $this->configured() && $this->state()->whereNotNull('last_successful_sync_at')->exists();
    }

    public function status(): string
    {
        $state = $this->state()->first();
        if ($state === null) {
            return 'not_configured';
        }
        if ($this->active($state)) {
            return $state->status;
        }

        return match ($state->status) {
            'queued', 'running', 'failed' => 'failed',
            'completed' => 'completed',
            default => 'up_to_date',
        };
    }

    public function requestUpdate(): string
    {
        $id = (string) Str::uuid();
        $status = DB::connection('advisor_dw')->transaction(function () use ($id): string {
            $state = $this->state()->lockForUpdate()->first();
            if ($state === null) {
                return 'not_configured';
            }
            if ($this->active($state)) {
                return $state->status;
            }
            $this->state()->update(['status' => 'queued', 'run_id' => $id, 'updated_at' => now()]);

            return 'dispatch';
        });
        if ($status !== 'dispatch') {
            return $status;
        }

        try {
            Bus::dispatch(new SyncAdvisorWarehouse($id));
        } catch (Throwable $exception) {
            $this->markFailed($id);
            throw $exception;
        }

        return $this->status();
    }

    public function publish(string $runId): void
    {
        $run = $this->state()->where('run_id', $runId);
        if ((clone $run)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()]) !== 1) {
            return;
        }

        $summary = app(AdvisorSummaryService::class);
        $history = app(AdvisorHistoryService::class);
        $dw = DB::connection('advisor_dw');
        $dw->transaction(function () use ($dw, $run, $summary, $history): void {
            $dw->table(self::STUDENTS)->delete();
            $students = Student::query()->studying()->lazyById(150, column: 'id');
            foreach ($students->chunk(150) as $chunk) {
                $rows = [];
                foreach ($chunk as $student) {
                    [$assessment, $year] = Cache::lock(StudentDataPaths::lockName($student->id), 120)->block(60, fn () => [
                        $summary->currentPlanAssessment($student->id, $student->student_code, (int) $student->study_plan_id),
                        $history->latestTermOf($student->id)['academic_year'] ?? null,
                    ]);
                    $rows[] = [
                        'student_code' => $student->student_code,
                        'cohort_year' => (int) $student->entry_year % 100,
                        'academic_year' => $year === null ? null : $year + 543,
                        'plan_status' => $assessment['status'],
                        'assessed' => $assessment['assessed'],
                        'pending_courses' => json_encode($this->pendingCourses($assessment['courses']), JSON_THROW_ON_ERROR),
                    ];
                }
                $dw->table(self::STUDENTS)->upsert($rows, ['student_code'], ['cohort_year', 'academic_year', 'plan_status', 'assessed', 'pending_courses']);
            }

            if ((clone $run)->where('status', 'running')->update([
                'status' => 'completed', 'updated_at' => now(), 'last_successful_sync_at' => now(),
            ]) !== 1) {
                throw new RuntimeException('The Advisor warehouse sync was superseded.');
            }
        });
    }

    public function markFailed(string $runId): void
    {
        $this->state()->where('run_id', $runId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'updated_at' => now()]);
    }

    public function summarize(array $authorizedStudentCodes, array $result): array
    {
        $db = DB::connection('advisor_dw');

        return $db->transaction(function () use ($db, $authorizedStudentCodes, $result): array {
            $courses = [];
            foreach (array_chunk($authorizedStudentCodes, 500) as $codes) {
                foreach ($db->table(self::STUDENTS)->whereIn('student_code', $codes)->get() as $student) {
                    if ($student->academic_year !== null) {
                        $result['academic_year'] = max($result['academic_year'] ?? 0, (int) $student->academic_year);
                    }
                    if ($student->plan_status !== 'unknown') {
                        $result['students_by_plan_status'][$student->plan_status]++;
                        $result['students_by_plan_status']['unknown']--;
                    }
                    $result['plan_coverage'] += (bool) $student->assessed;
                    foreach (json_decode($student->pending_courses, true, 512, JSON_THROW_ON_ERROR) as $course) {
                        $key = $course['code'].':'.$student->cohort_year;
                        $courses[$key] ??= [
                            'subject_code' => $course['code'], 'subject_name' => $course['name'],
                            'cohort_year' => (int) $student->cohort_year, 'f' => 0, 'w' => 0, 'n' => 0, 'unknown' => 0, 'people' => 0,
                        ];
                        $courses[$key]['subject_name'] ??= $course['name'];
                        $courses[$key]['people']++;
                        foreach ($course['reasons'] ?: ['unknown'] as $reason) {
                            $courses[$key][$reason]++;
                        }
                    }
                }
            }
            ksort($courses, SORT_STRING);
            $result['courses'] = array_values($courses);

            return $result;
        });
    }

    private function pendingCourses(array $rows): array
    {
        $courses = [];
        foreach ($rows as $row) {
            $code = trim((string) ($row['course_code'] ?? ''));
            if (! preg_match('/^[0-9]{8}$/D', $code)) {
                continue;
            }
            $name = trim((string) ($row['course_name'] ?? ''));
            $courses[$code] ??= ['code' => $code, 'name' => null, 'reasons' => []];
            if ($name !== '' && $name !== '-') {
                $courses[$code]['name'] ??= $name;
            }
            $grades = array_map('trim', explode(',', strtolower((string) ($row['grade_letter'] ?? ''))));
            $courses[$code]['reasons'] = array_values(array_intersect(['f', 'w', 'n'], [...$courses[$code]['reasons'], ...$grades]));
        }

        foreach ($courses as &$course) {
            if (in_array('f', $course['reasons'], true) || in_array('w', $course['reasons'], true)) {
                $course['reasons'] = array_values(array_diff($course['reasons'], ['n']));
            }
        }
        unset($course);

        return array_values($courses);
    }

    private function state(): Builder
    {
        return DB::connection('advisor_dw')->table(self::STATE)->where('id', 1);
    }

    private function active(object $state): bool
    {
        return in_array($state->status, ['queued', 'running'], true)
            && $state->updated_at !== null && Carbon::parse($state->updated_at)->gt(now()->subHours(2));
    }
}
