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
 * Without a configured warehouse there are simply no students: the pages show
 * that they have no data. A configured warehouse that cannot be reached is an error.
 */
class WarehouseStudents
{
    private const STATUSES = ['enrolled' => Status::STUDYING, 'graduated' => Status::GRADUATED, 'terminated' => Status::RETIRED, 'resigned' => Status::RETIRED];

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

    public function rows(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null): Collection
    {
        if ($teacherId === null && $departmentId === null) {
            return collect();
        }
        $departmentKey = $departmentId === null ? null : $this->departmentKey($departmentId);

        $rows = collect($this->students())
            ->filter(fn (object $row): bool => ($teacherId === null || $row->teacher_id === $teacherId)
                && ($departmentKey === null || $row->department_key === $departmentKey)
                && ($curriculumIds === null || in_array($row->curriculum_id, $curriculumIds, true)))
            ->sortBy('student_code')
            ->values();
        foreach ($rows as $row) {
            $this->wanted[$row->id] = $row->id;
        }

        // Copies: the overview overwrites the figures of a row when a past term is shown.
        return $rows->map(fn (object $row): object => clone $row);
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
        $departmentKey = $departmentId === null ? null : $this->departmentKey($departmentId);

        return collect($this->students())
            ->filter(fn (object $row): bool => $row->teacher_id !== null && ($departmentKey === null || $row->department_key === $departmentKey))
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows, string $teacherId): array => ['teacher_id' => $teacherId,
                'teacher_full_name' => $rows->first()->teacher_full_name, 'student_count' => $rows->count()])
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
        $departmentKey = $this->departmentKey($departmentId);
        $used = collect($this->students())->where('department_key', $departmentKey)->pluck('curriculum_id')->unique()->all();

        return $this->db()->table('dim_curriculum as curriculum')
            ->join('dim_department as department', 'department.department_key', '=', 'curriculum.department_key')
            ->whereIn('curriculum.curriculum_key', $used)
            ->orderBy('curriculum.curriculum_key')
            ->get(['curriculum.curriculum_key', 'curriculum.curriculum_name_th', 'curriculum.curriculum_year', 'department.department_name_th'])
            ->all();
    }

    /** The grade attempts of one student, in the shape of the stored attempts of Education. */
    public function attempts(int $id): array
    {
        $this->load($id);

        return $this->attempts[$id] ?? [];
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

        foreach (array_chunk($keys, 500) as $chunk) {
            $studyYears = [];
            $statuses = [];
            foreach ($this->db()->table('fact_student_term_snapshot as snapshot')
                ->join('dim_academic_term as term', 'term.term_key', '=', 'snapshot.term_key')
                ->whereIn('snapshot.student_key', $chunk)
                ->get(['snapshot.student_key', 'snapshot.study_year_level', 'snapshot.plan_status', 'term.academic_year', 'term.semester']) as $row) {
                $term = ((int) $row->academic_year - 543).'-'.(int) $row->semester;
                $studyYears[$row->student_key][$term] = $row->study_year_level === null ? null : (int) $row->study_year_level;
                $statuses[$row->student_key][$term] = (string) $row->plan_status;
            }

            foreach ($this->db()->table('fact_student_course as course')
                ->join('dim_subject as subject', 'subject.subject_key', '=', 'course.subject_key')
                ->join('dim_academic_term as term', 'term.term_key', '=', 'course.term_key')
                ->join('dim_grade as grade', 'grade.grade_key', '=', 'course.grade_key')
                ->whereIn('course.student_key', $chunk)
                ->orderBy('term.term_order')
                ->get(['course.student_key', 'course.credit_registered', 'course.grade_point', 'subject.subject_code', 'subject.subject_name_th',
                    'term.academic_year', 'term.semester', 'term.semester_name', 'grade.grade_letter', 'grade.counts_in_gpa']) as $row) {
                $year = (int) $row->academic_year - 543;
                $this->attempts[$this->idByKey[$row->student_key]][] = [
                    'course_code' => (string) $row->subject_code, 'course_name' => (string) $row->subject_name_th,
                    'academic_year' => $year, 'semester_order' => (int) $row->semester, 'semester_name' => (string) $row->semester_name,
                    'study_year' => $studyYears[$row->student_key][$year.'-'.(int) $row->semester] ?? null,
                    'grade_letter' => (string) $row->grade_letter,
                    'grade_point' => $row->counts_in_gpa && $row->grade_point !== null ? (float) $row->grade_point : null,
                    'credit' => (int) $row->credit_registered,
                ];
            }

            $subjects = [];
            $plan = $this->db()->table('fact_student_plan')->whereIn('student_key', $chunk)
                ->orderBy('planned_year')->orderBy('planned_semester')->orderBy('subject_code')->get();
            foreach ($this->db()->table('dim_subject')->whereIn('subject_code', $plan->pluck('subject_code')->unique()->values()->all())
                ->orderBy('is_latest_version')->orderBy('subject_key')->get() as $subject) {
                $subjects[$subject->subject_code] = $subject; // the latest version wins
            }
            foreach ($plan as $row) {
                $id = $this->idByKey[$row->student_key];
                $student = $students[$id];
                $code = (string) $row->subject_code;
                $this->plans[$id]['data'][$code] = [
                    'course_code' => $code, 'course_name' => $subjects[$code]->subject_name_th ?? $code,
                    'credit' => isset($subjects[$code]) ? (int) $subjects[$code]->credit : null,
                    'plan_study_year' => (int) $row->planned_year, 'plan_semester_order' => (int) $row->planned_semester,
                    'plan_study_period' => null,
                    'plan_year_be' => $student->entry_year + 543 + (int) $row->planned_year - 1,
                ];
            }
            foreach ($chunk as $key) {
                $id = $this->idByKey[$key];
                if (isset($this->plans[$id]) || isset($statuses[$key])) {
                    $this->plans[$id] = ['data' => $this->plans[$id]['data'] ?? [], 'statuses' => $statuses[$key] ?? []];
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
                'snapshot.plan_status', 'snapshot.gpax_cumulative', 'term.academic_year', 'term.semester']) as $row) {
            $latest[$row->student_key] = $row; // ordered by term: the last one stays
        }
        $education = DB::table('students')->whereNull('deleted_at')->get(['id', 'student_code', 'study_plan_id'])->keyBy('student_code');

        $this->students = [];
        foreach ($db->table('dim_student')->get() as $student) {
            $key = (int) $student->student_key;
            $code = (string) $student->student_code;
            // A student Education does not have cannot be opened: a negative id keeps it unique.
            $id = (int) ($education[$code]->id ?? -$key);
            $admission = $admissions[$key] ?? null;
            $snapshot = $latest[$key] ?? null;
            $advisor = $snapshot === null || $snapshot->advisor_key === null ? null : ($advisors[$snapshot->advisor_key] ?? null);
            $curriculum = $admission === null ? null : ($curricula[$admission->curriculum_key] ?? null);
            $tcas = $admission->tcas_key ?? null;

            $this->idByKey[$key] = $id;
            $this->students[$id] = (object) [
                'id' => $id, 'student_key' => $key, 'student_code' => $code,
                'full_name_th' => trim($student->first_name.' '.$student->last_name),
                'study_plan_id' => (int) ($education[$code]->study_plan_id ?? 0),
                'entry_year' => (int) $student->admission_year - 543,
                'study_year' => $snapshot?->study_year_level === null ? null : (int) $snapshot->study_year_level,
                'gpax' => $snapshot?->gpax_cumulative === null ? null : round((float) $snapshot->gpax_cumulative, 2),
                'updated_at' => null,
                'status_name' => self::STATUSES[$snapshot->registry_status ?? ''] ?? '',
                'teacher_id' => $advisor === null ? null : (string) $advisor->advisor_code,
                'teacher_full_name' => $advisor?->full_name_th,
                'advisor_name' => $advisor === null ? null : ($advisor->full_name_th ?: (string) $advisor->advisor_code),
                'admission_channel' => $tcas === null ? null : ($channels[$tcas] ?? null),
                'curriculum_id' => $admission === null ? null : (int) $admission->curriculum_key,
                'department_key' => $admission === null ? null : (int) $admission->department_key,
                'duration_years' => $curriculum === null ? null : (int) $curriculum->duration_years,
                'latest_term' => $snapshot === null ? null : ['academic_year' => (int) $snapshot->academic_year - 543,
                    'semester_order' => (int) $snapshot->semester, 'plan_status' => (string) $snapshot->plan_status],
            ];
        }

        return $this->students;
    }

    /** The department of the warehouse with the same name as the department of Education. */
    private function departmentKey(int $departmentId): int
    {
        if (! $this->configured()) {
            return -1;
        }
        $name = DB::table('system_departments')->where('id', $departmentId)->value('th_name');
        $key = $name === null ? null : $this->db()->table('dim_department')->where('department_name_th', $name)->value('department_key');

        return $key === null ? -1 : (int) $key;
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
