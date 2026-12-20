<?php

namespace App\Services\Students\Warehouse;

use App\Constants\Status;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The students of student_dw as the dashboards need them.
 *
 * Everything about a student (advisor, status, study year, GPAX, grades, study
 * plan, plan status) comes from the warehouse. Only the id is that of Education,
 * so that the pages can still open a student, and the id of the study plan.
 *
 * The department_key of the warehouse is the id of the department in Education
 * (system_departments.id): whoever fills the warehouse has to use those numbers.
 *
 * Without a configured warehouse there are simply no students: the pages show
 * that they have no data. A configured warehouse that cannot be reached is an error.
 */
class WarehouseStudents
{
    private const STATUSES = ['enrolled' => Status::STUDYING, 'graduated' => Status::GRADUATED, 'terminated' => Status::RETIRED, 'resigned' => Status::RETIRED];
    private const REGISTRY_KINDS = ['enrolled' => 'studying', 'graduated' => 'graduated', 'terminated' => 'retired', 'resigned' => 'retired', 'leave' => 'other', 'unknown' => 'other'];

    /** @var array<int, object>|null students by id */
    private ?array $students = null;

    /** @var array<int, int> ids by student_key */
    private array $idByKey = [];

    /** @var array<int, int> ids asked for and not loaded yet */
    private array $wanted = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $attempts = [];

    /** @var array<int, array<string, mixed>> */
    private array $plans = [];

    /** @var array<int, array<string, array<string, mixed>>> */
    private array $termSnapshots = [];
    private array $snapshotRoster = [];
    private array $sourcePlanIds = [];

    public function sourcePlanIds(int $curriculumId): array
    {
        $this->students();
        return $this->sourcePlanIds[$curriculumId] ?? [];
    }

    public function rows(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null, ?array $asOf = null, bool $history = false): Collection
    {
        if ($teacherId === null && $departmentId === null) {
            return collect();
        }
        $scope = ['teacher_id' => $teacherId, 'department_key' => $departmentId, 'curriculum_ids' => $curriculumIds];
        $rows = [];
        foreach ($this->students() as $student) {
            $row = clone $student;
            if ($history || $asOf !== null) {
                $snapshots = collect($this->snapshotRoster[$student->student_key] ?? []);
                $matched = $snapshots->filter(function (array $snapshot) use ($scope, $asOf, $history): bool {
                    $period = [$snapshot['year'], $snapshot['semester']];
                    return self::matchesScope($snapshot, $scope)
                        && ($asOf === null || ($history ? $period <= $asOf : $period === $asOf));
                })->last();
                if ($matched === null) {
                    if (! $history || $snapshots->isNotEmpty() || ! self::matchesScope((array) $row, $scope)) {
                        continue;
                    }
                } else {
                    foreach (['teacher_id', 'teacher_full_name', 'advisor_name', 'department_key', 'curriculum_id', 'duration_years', 'admission_channel'] as $field) {
                        $row->$field = $matched[$field];
                    }
                }
                $row->history_scope = $scope;
            } elseif (! self::matchesScope((array) $row, $scope)) {
                continue;
            }
            $this->wanted[$row->id] = $row->id;
            $rows[] = $row;
        }

        return collect($rows)->sortBy('student_code')->values();
    }

    public static function matchesScope(array $row, array $scope): bool
    {
        return ($scope['teacher_id'] === null || $row['teacher_id'] === $scope['teacher_id'])
            && ($scope['department_key'] === null || $row['department_key'] === $scope['department_key'])
            && ($scope['curriculum_ids'] === null || in_array($row['curriculum_id'], $scope['curriculum_ids'], true));
    }

    public function find(int $id): ?object
    {
        return $this->students()[$id] ?? null;
    }

    public function findByCode(string $studentCode): ?object
    {
        foreach ($this->students() as $row) {
            if ($row->student_code === $studentCode) {
                return $row;
            }
        }

        return null;
    }

    /** @return list<array{teacher_id: string, teacher_full_name: string|null, student_count: int}> */
    public function advisors(?int $departmentId = null): array
    {
        $students = $this->students();
        $withoutSnapshots = collect($students)->filter(fn (object $student): bool => $student->latest_term === null)->map(fn (object $student): array => (array) $student);

        return collect($this->snapshotRoster)->flatMap(fn (array $snapshots): array => array_values($snapshots))->concat($withoutSnapshots)
            ->filter(fn (array $row): bool => $row['teacher_id'] !== null && ($departmentId === null || $row['department_key'] === $departmentId))
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows, string $teacherId): array => ['teacher_id' => $teacherId,
                'teacher_full_name' => $rows->first()['teacher_full_name'], 'student_count' => $rows->pluck('student_key')->unique()->count()])
            ->sortBy([['teacher_full_name', 'asc'], ['teacher_id', 'asc']])
            ->values()
            ->all();
    }

    public function teacherName(string $teacherId): ?string
    {
        if (! $this->configured()) {
            return null;
        }
        $name = $this->db()->table('dim_advisor')->where('advisor_code', $teacherId)->value('full_name_th');

        return $name === null ? null : (string) $name;
    }

    /** @return list<object> the curricula the students of a department follow */
    public function curricula(int $departmentId): array
    {
        if (! $this->configured()) {
            return [];
        }
        $students = $this->students();
        $used = collect($this->snapshotRoster)->flatMap(fn (array $snapshots): array => array_values($snapshots))
            ->where('department_key', $departmentId)->pluck('curriculum_id')
            ->concat(collect($students)->where('department_key', $departmentId)->pluck('curriculum_id'))->filter()->unique()->all();
        $maps = $this->db()->table('map_source_course')->get()->groupBy('curriculum_key');

        return $this->db()->table('dim_curriculum as curriculum')
            ->join('dim_department as department', 'department.department_key', '=', 'curriculum.department_key')
            ->whereIn('curriculum.curriculum_key', $used)
            ->orderBy('curriculum.curriculum_key')
            ->get(['curriculum.*', 'department.department_name_th'])
            ->map(function (object $row) use ($maps): object {
                $row->source_plan_ids = ($maps[$row->curriculum_key] ?? collect())->pluck('source_course_id')->map(fn ($id) => (int) $id)->all();

                return $row;
            })
            ->all();
    }

    /** The grade attempts of one student, in the shape of the stored attempts of Education. */
    public function attempts(int $id): array
    {
        $this->load($id);

        return $this->attempts[$id] ?? [];
    }

    /** The exact registry snapshot of each term, even if it has no grade attempts. */
    public function termSnapshots(int $id): array
    {
        $this->load($id);

        return $this->termSnapshots[$id] ?? [];
    }

    /**
     * The study plan of one student with the plan status of every term.
     *
     * @return array{data: array<string, array<string, mixed>>, statuses: array<string, string>}|null
     */
    public function plan(int $id): ?array
    {
        $this->load($id);

        return $this->plans[$id] ?? null;
    }

    /** Loads the grades, plans and statuses of every student asked for, in one go. */
    private function load(int $id): void
    {
        if (array_key_exists($id, $this->attempts)) {
            return;
        }
        $this->wanted[$id] = $id;
        $students = $this->students();
        $ids = array_diff_key($this->wanted, $this->attempts);
        $this->wanted = [];

        $keys = [];
        foreach ($ids as $wanted) {
            $this->attempts[$wanted] = [];
            if (isset($students[$wanted])) {
                $keys[] = $students[$wanted]->student_key;
            }
        }

        if ($keys === []) {
            return;
        }
        $db = $this->db();
        $gradeColumns = ['grade.grade_letter', 'grade.counts_in_gpa', 'grade.is_pass', 'grade.is_withdrawn'];

        foreach (array_chunk($keys, 500) as $chunk) {
            $studyYears = [];
            $statuses = [];
            foreach ($this->db()->table('fact_student_term_snapshot as snapshot')
                ->join('dim_academic_term as term', 'term.term_key', '=', 'snapshot.term_key')
                ->whereIn('snapshot.student_key', $chunk)
                ->get(['snapshot.student_key', 'snapshot.study_year_level', 'snapshot.registry_status', 'snapshot.gpax_cumulative',
                    'snapshot.plan_status', 'snapshot.grade_tier', 'snapshot.is_at_risk', 'term.academic_year', 'term.semester', 'term.semester_name']) as $row) {
                $year = (int) $row->academic_year - 543;
                $semester = (int) $row->semester;
                $term = $year.'-'.$semester;
                $studyYears[$row->student_key][$term] = $row->study_year_level === null ? null : (int) $row->study_year_level;
                $statuses[$row->student_key][$term] = (string) $row->plan_status;
                $this->termSnapshots[$this->idByKey[$row->student_key]][$term] = [
                    'year' => $year, 'semester' => $semester, 'name' => (string) $row->semester_name,
                    'study_year' => $studyYears[$row->student_key][$term],
                    'gpax' => $row->gpax_cumulative === null ? null : round((float) $row->gpax_cumulative, 2),
                    'registry_status' => (string) $row->registry_status,
                    'status' => self::REGISTRY_KINDS[$row->registry_status] ?? 'other',
                    'grade_tier' => (string) $row->grade_tier, 'is_at_risk' => (bool) $row->is_at_risk,
                    ...($this->snapshotRoster[$row->student_key][$term] ?? []),
                ];
            }

            foreach ($this->db()->table('fact_student_course as course')
                ->join('dim_subject as subject', 'subject.subject_key', '=', 'course.subject_key')
                ->join('dim_academic_term as term', 'term.term_key', '=', 'course.term_key')
                ->join('dim_grade as grade', 'grade.grade_key', '=', 'course.grade_key')
                ->whereIn('course.student_key', $chunk)
                ->orderBy('term.term_order')
                ->get(['course.*', 'subject.subject_code', 'subject.subject_name_th',
                    'term.academic_year', 'term.semester', 'term.semester_name', ...$gradeColumns]) as $row) {
                if ((int) $row->grade_key === 0) {
                    continue;
                }
                $year = (int) $row->academic_year - 543;
                $creditUnit = $row->credit_unit;
                $enrollmentType = $row->enrollment_type === 'audit' ? 'audit' : ($creditUnit === 'hours' ? 'hour' : 'credit');
                $this->attempts[$this->idByKey[$row->student_key]][] = [
                    'course_code' => (string) $row->subject_code, 'course_name' => (string) $row->subject_name_th,
                    'academic_year' => $year, 'semester_order' => (int) $row->semester, 'semester_name' => (string) $row->semester_name,
                    'study_year' => $studyYears[$row->student_key][$year.'-'.(int) $row->semester] ?? null,
                    'grade_letter' => (string) $row->grade_letter,
                    'grade_key' => (int) $row->grade_key,
                    'grade_point' => $enrollmentType === 'credit' && $row->counts_in_gpa && $row->grade_point !== null ? (float) $row->grade_point : null,
                    'credit' => (int) $row->credit_registered,
                    'credit_unit' => $creditUnit, 'enrollment_type' => $enrollmentType,
                    'is_pass' => (bool) $row->is_pass, 'is_withdrawn' => (bool) $row->is_withdrawn,
                ];
            }

            $subjects = [];
            $plan = $this->db()->table('fact_student_plan')->whereIn('student_key', $chunk)
                ->orderBy('planned_year')->orderBy('planned_semester')->orderBy('subject_code')->get();
            $plannedTerms = $db->table('dim_academic_term')
                ->whereIn('term_key', $plan->pluck('planned_term_key')->filter()->unique()->values()->all())
                ->get()->keyBy('term_key');
            foreach ($this->db()->table('dim_subject')->whereIn('subject_code', $plan->pluck('subject_code')->unique()->values()->all())
                ->where('is_latest_version', 1)->get() as $subject) {
                $subjects[$subject->subject_code] = $subject;
            }
            foreach ($plan as $row) {
                $id = $this->idByKey[$row->student_key];
                $student = $students[$id];
                $code = (string) $row->subject_code;
                $plannedTerm = $plannedTerms[$row->planned_term_key ?? 0] ?? null;
                $creditUnit = $row->credit_unit;
                $this->plans[$id]['curricula'][(int) $row->curriculum_key][$code] = [
                    'course_code' => $code, 'course_name' => $subjects[$code]->subject_name_th ?? $code,
                    'credit' => $creditUnit === 'credits' && isset($subjects[$code]) ? (int) $subjects[$code]->credit : null,
                    'credit_unit' => $creditUnit, 'enrollment_type' => $creditUnit === 'hours' ? 'hour' : 'credit',
                    'plan_study_year' => (int) $row->planned_year,
                    'plan_semester_order' => (int) ($plannedTerm->semester ?? $row->planned_semester),
                    'plan_study_period' => $plannedTerm->semester_name ?? null,
                    'plan_year_be' => (int) ($plannedTerm->academic_year ?? ($student->entry_year + 543 + (int) $row->planned_year - 1)),
                    'planned_academic_year' => $plannedTerm === null ? null : (int) $plannedTerm->academic_year - 543,
                    'is_on_plan' => (bool) $row->is_on_plan, 'plan_course_status' => (string) $row->plan_course_status,
                ];
            }
            foreach ($chunk as $key) {
                $id = $this->idByKey[$key];
                if (isset($this->plans[$id]) || isset($statuses[$key])) {
                    $curricula = $this->plans[$id]['curricula'] ?? [];
                    $this->plans[$id] = ['data' => $curricula[$students[$id]->curriculum_id] ?? [], 'curricula' => $curricula,
                        'curriculum_by_term' => array_map(fn (array $snapshot): int => $snapshot['curriculum_id'], $this->snapshotRoster[$key] ?? []),
                        'current_curriculum' => $students[$id]->curriculum_id,
                        'statuses' => $statuses[$key] ?? [], 'latest_term' => $students[$id]->latest_term];
                }
            }
        }
    }

    /** @return array<int, object> */
    private function students(): array
    {
        if ($this->students !== null) {
            return $this->students;
        }
        if (! $this->configured()) {
            return $this->students = [];
        }

        $db = $this->db();
        $admissions = $db->table('fact_student_admissions')->get()->keyBy('student_key');
        $advisors = $db->table('dim_advisor')->get()->keyBy('advisor_key');
        $curricula = $db->table('dim_curriculum')->get()->keyBy('curriculum_key');
        $channels = $db->table('dim_tcas_channel')->pluck('round_name', 'tcas_key');
        $latest = [];
        foreach ($db->table('fact_student_term_snapshot as snapshot')
            ->join('dim_academic_term as term', 'term.term_key', '=', 'snapshot.term_key')
            ->orderBy('term.term_order')
            ->get(['snapshot.student_key', 'snapshot.advisor_key', 'snapshot.study_year_level', 'snapshot.registry_status',
                'snapshot.plan_status', 'snapshot.gpax_cumulative', 'snapshot.grade_tier', 'snapshot.is_at_risk',
                'snapshot.curriculum_key', 'snapshot.department_key', 'snapshot.tcas_key', 'term.academic_year', 'term.semester']) as $row) {
            $latest[$row->student_key] = $row; // ordered by term: the last one stays
            $advisor = $advisors[$row->advisor_key] ?? null;
            $curriculum = $curricula[$row->curriculum_key] ?? null;
            $year = (int) $row->academic_year - 543;
            $semester = (int) $row->semester;
            $this->snapshotRoster[$row->student_key]["$year-$semester"] = [
                'student_key' => (int) $row->student_key, 'year' => $year, 'semester' => $semester,
                'teacher_id' => $advisor?->advisor_code === null ? null : (string) $advisor->advisor_code,
                'teacher_full_name' => $advisor?->full_name_th,
                'advisor_name' => $advisor === null ? null : ($advisor->full_name_th ?: (string) $advisor->advisor_code),
                'department_key' => (int) $row->department_key, 'curriculum_id' => (int) $row->curriculum_key,
                'duration_years' => $curriculum === null ? null : (int) $curriculum->duration_years,
                'admission_channel' => $channels[$row->tcas_key] ?? null,
            ];
        }
        $education = DB::table('students')->whereNull('deleted_at')->get(['id', 'student_code', 'study_plan_id', 'curriculum_id'])->keyBy('student_code');
        $sourcePlans = $db->table('map_source_course')->get()->groupBy('curriculum_key');
        foreach ($sourcePlans as $curriculumId => $mapped) {
            $this->sourcePlanIds[(int) $curriculumId] = $mapped->pluck('source_course_id')->map(fn ($id) => (int) $id)->all();
        }

        $this->students = [];
        foreach ($db->table('dim_student')->get() as $student) {
            $key = (int) $student->student_key;
            $code = (string) $student->student_code;
            // A student Education does not have cannot be opened: a negative id keeps it unique.
            $id = (int) ($education[$code]->id ?? -$key);
            $admission = $admissions[$key] ?? null;
            $snapshot = $latest[$key] ?? null;
            $advisor = $snapshot === null ? ($advisors[$admission->initial_advisor_key ?? null] ?? null)
                : ($advisors[$snapshot->advisor_key] ?? null);
            $curriculumKey = $snapshot->curriculum_key ?? $admission->curriculum_key ?? null;
            $curriculum = $curricula[$curriculumKey] ?? null;
            $tcas = $snapshot->tcas_key ?? $admission->tcas_key ?? null;
            $mappedPlans = $sourcePlans[$curriculumKey] ?? collect();
            $studyPlanId = (int) ($education[$code]->study_plan_id ?? 0);
            if (! $mappedPlans->contains('source_course_id', $studyPlanId)) {
                $studyPlanId = $mappedPlans->count() === 1 ? (int) $mappedPlans->first()->source_course_id : 0;
            }

            $this->idByKey[$key] = $id;
            $this->students[$id] = (object) [
                'id' => $id, 'student_key' => $key, 'student_code' => $code,
                'full_name_th' => trim($student->first_name.' '.$student->last_name),
                'study_plan_id' => $studyPlanId,
                'entry_year' => (int) $student->admission_year - 543,
                'study_year' => $snapshot?->study_year_level === null ? null : (int) $snapshot->study_year_level,
                'gpax' => $snapshot?->gpax_cumulative === null ? null : round((float) $snapshot->gpax_cumulative, 2),
                'grade_tier' => $snapshot?->grade_tier ?? 'unknown', 'is_at_risk' => (bool) ($snapshot?->is_at_risk ?? false),
                'updated_at' => null,
                'status_name' => self::STATUSES[$snapshot->registry_status ?? ''] ?? '',
                'registry_status' => $snapshot?->registry_status,
                'teacher_id' => $advisor?->advisor_code === null ? null : (string) $advisor->advisor_code,
                'teacher_full_name' => $advisor?->full_name_th,
                'advisor_name' => $advisor === null ? null : ($advisor->full_name_th ?: (string) $advisor->advisor_code),
                'admission_channel' => $tcas === null ? null : ($channels[$tcas] ?? null),
                'curriculum_id' => $curriculumKey === null ? null : (int) $curriculumKey,
                'department_key' => isset($snapshot->department_key) ? (int) $snapshot->department_key : ($admission === null ? null : (int) $admission->department_key),
                'duration_years' => $curriculum === null ? null : (int) $curriculum->duration_years,
                'latest_term' => $snapshot === null ? null : ['academic_year' => (int) $snapshot->academic_year - 543,
                    'semester_order' => (int) $snapshot->semester, 'plan_status' => (string) $snapshot->plan_status],
            ];
        }

        return $this->students;
    }

    private function configured(): bool
    {
        return (bool) config('database.connections.advisor_dw.host');
    }

    private function db(): ConnectionInterface
    {
        $connection = DB::connection('advisor_dw');
        try {
            $connection->getPdo();
        } catch (Throwable $exception) {
            // The database message names hosts and accounts: log it, do not send it.
            report($exception);
            abort(503, 'เชื่อมต่อฐานข้อมูล student_dw ไม่ได้ กรุณาลองใหม่ภายหลัง');
        }

        return $connection;
    }
}
