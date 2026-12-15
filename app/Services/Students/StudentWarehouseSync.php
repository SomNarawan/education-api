<?php

namespace App\Services\Students;

use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Models\Student;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Copies the students of Education into the student_dw warehouse.
 *
 * Education is the source for every student it holds grades of: their rows in
 * fact_student_course, fact_student_term_snapshot and fact_student_plan are
 * deleted and written again. Students without grades in Education, and
 * everything else in the warehouse, are not touched. The dimension tables only
 * gain rows (a student, advisor, term, subject, grade, department or curriculum
 * the warehouse does not know yet), so running it twice gives the same result and
 * an empty warehouse (only the tables) is filled in completely.
 */
class StudentWarehouseSync
{
    private const CONNECTION = 'advisor_dw_sync';

    private const SEMESTER_NAMES = [1 => 'ภาคต้น', 2 => 'ภาคปลาย', 3 => 'ภาคฤดูร้อน'];

    private const PASS = ['A', 'B+', 'B', 'C+', 'C', 'D+', 'D', 'P', 'S'];

    private const GRADE_POINTS = ['A' => 4.0, 'B+' => 3.5, 'B' => 3.0, 'C+' => 2.5, 'C' => 2.0, 'D+' => 1.5, 'D' => 1.0, 'F' => 0.0];

    /** The grade scale of the warehouse: key, letter, point, is_pass, counts_in_gpa, is_withdrawn. */
    private const GRADE_SCALE = [
        [0, 'NONE', null, 0, 0, 0], [1, 'A', 4.00, 1, 1, 0], [2, 'B+', 3.50, 1, 1, 0], [3, 'B', 3.00, 1, 1, 0],
        [4, 'C+', 2.50, 1, 1, 0], [5, 'C', 2.00, 1, 1, 0], [6, 'D+', 1.50, 1, 1, 0], [7, 'D', 1.00, 1, 1, 0],
        [8, 'F', 0.00, 0, 1, 0], [9, 'W', null, 0, 0, 1], [10, 'P', null, 1, 0, 0], [11, 'S', null, 1, 0, 0],
        [12, 'U', null, 0, 0, 0], [13, 'NP', null, 0, 0, 0], [14, 'I', null, 0, 0, 0], [15, 'OPEN', null, 0, 0, 0],
        [16, 'UNK', null, 0, 0, 0],
    ];

    /** @var array<int, array>|null CMIS curricula by id, asked for once and only when a new student needs one */
    private ?array $cmisCurricula = null;

    public function __construct(
        private readonly AdvisorHistoryService $history,
        private readonly CmisApi $cmis,
    ) {}

    /**
     * @return array<string, int|list<string>> what was (or, in a dry run, would be) written, and the
     *                                         Education curricula that matched no curriculum of the warehouse
     */
    public function run(bool $dryRun = false): array
    {
        $db = DB::connection(self::CONNECTION);
        $students = Student::query()->get();
        $standings = $this->history->standings($students);
        $statusNames = DB::table('student_statuses')->pluck('status_name', 'id');

        $grades = $db->table('dim_grade')->pluck('grade_key', 'grade_letter')->all();
        $newGrades = $this->missingGrades($grades, $db->table('dim_grade')->pluck('grade_letter', 'grade_key')->all());
        foreach ($newGrades as $row) {
            $grades[$row['grade_letter']] = $row['grade_key'];
        }
        $curricula = $db->table('dim_curriculum')->get()->keyBy('curriculum_key');
        $curriculumKeys = $curricula->pluck('curriculum_key', 'curriculum_code')->all();
        $departments = $db->table('dim_department')->get()->keyBy('department_key');
        $unmatched = [];
        $warehouseStudents = $db->table('dim_student')->get()->keyBy('student_code');
        $admissions = $db->table('fact_student_admissions')->get()->keyBy('student_key');
        $termKeys = [];
        foreach ($db->table('dim_academic_term')->get() as $term) {
            $termKeys[$term->academic_year * 10 + $term->semester] = (int) $term->term_key;
        }
        $subjects = [];
        foreach ($db->table('dim_subject')->orderBy('is_latest_version')->orderBy('subject_key')->get() as $subject) {
            $subjects[$subject->subject_code] = $subject; // the latest version wins
        }
        $advisorKeys = $db->table('dim_advisor')->pluck('advisor_key', 'advisor_code')->map(fn ($key) => (int) $key)->all();

        $next = [
            'student' => (int) $db->table('dim_student')->max('student_key'),
            'term' => (int) $db->table('dim_academic_term')->max('term_key'),
            'subject' => (int) $db->table('dim_subject')->max('subject_key'),
            'advisor' => (int) $db->table('dim_advisor')->max('advisor_key'),
            'department' => (int) $departments->max('department_key'),
            'curriculum' => (int) $curricula->max('curriculum_key'),
        ];
        $new = ['grades' => $newGrades, 'departments' => [], 'curricula' => [], 'students' => [], 'admissions' => [], 'terms' => [], 'subjects' => [], 'advisors' => []];
        $facts = ['course' => [], 'snapshot' => [], 'plan' => []];
        $synced = [];
        $stats = ['students' => 0, 'new_students' => 0, 'no_attempts' => 0, 'skipped_no_curriculum' => 0];

        foreach ($students as $student) {
            $code = (string) $student->student_code;
            $attempts = $this->usableAttempts($this->history->attemptsOf((int) $student->id));
            if ($attempts === []) {
                $stats['no_attempts']++;

                continue;
            }

            $existing = $warehouseStudents[$code] ?? null;
            $curriculumKey = $existing !== null && isset($admissions[$existing->student_key])
                ? (int) $admissions[$existing->student_key]->curriculum_key
                : $this->curriculumKeyOf($student, $curricula, $curriculumKeys, $departments, $next, $new);
            if ($curriculumKey === null) {
                $stats['skipped_no_curriculum']++;
                $unmatched[(string) ($student->curriculum_code ?: 'curriculum_id '.$student->curriculum_id)] = true;

                continue;
            }
            $curriculum = $curricula[$curriculumKey];
            $entryBe = (int) $student->entry_year + 543;

            // Dimension rows this student needs.
            foreach ($attempts as $attempt) {
                $order = ((int) $attempt['academic_year'] + 543) * 10 + (int) $attempt['semester_order'];
                if (! isset($termKeys[$order])) {
                    $termKeys[$order] = ++$next['term'];
                    $new['terms'][] = $this->termRow($termKeys[$order], intdiv($order, 10), $order % 10);
                }
            }
            if ($existing === null) {
                $key = ++$next['student'];
                $cohort = (int) substr($code, 0, 2);
                $new['students'][] = ['student_key' => $key, 'student_code' => $code, 'first_name' => mb_substr((string) $student->first_name_th, 0, 50),
                    'last_name' => mb_substr((string) $student->last_name_th, 0, 50), 'gender' => null, 'cohort_year' => $cohort,
                    'admission_year' => $entryBe, 'education_level' => 'ปริญญาตรี'];
                $new['admissions'][] = ['curriculum_key' => $curriculumKey, 'cohort_year' => $cohort, 'student_key' => $key,
                    'admission_term_key' => $termKeys[$entryBe * 10 + 1] ?? null, 'department_key' => $curriculum->department_key,
                    'tcas_key' => null, 'school_key' => null, 'initial_advisor_key' => null, 'intake_count' => 1, 'high_school_gpa' => null];
                $tcas = null;
                $stats['new_students']++;
            } else {
                $key = (int) $existing->student_key;
                $cohort = (int) $existing->cohort_year;
                $tcas = $admissions[$key]->tcas_key ?? null;
            }
            $teacherId = (string) $student->teacher_id;
            if ($teacherId !== '' && ! isset($advisorKeys[$teacherId])) {
                $advisorKeys[$teacherId] = ++$next['advisor'];
                $new['advisors'][] = ['advisor_key' => $next['advisor'], 'advisor_code' => $teacherId, 'academic_title' => null,
                    'full_name_th' => $student->teacher_full_name ?: $teacherId, 'department_key' => $curriculum->department_key];
            }

            $plan = $this->history->planOf((int) $student->study_plan_id, $code)['data'] ?? [];
            $planByCode = [];
            foreach ($plan as $row) {
                $planByCode[$row['course_code']] = $row;
            }
            $subjectFor = function (string $courseCode, array $attempt = []) use (&$subjects, &$new, &$next, $planByCode, $curriculum): object {
                if (isset($subjects[$courseCode])) {
                    return $subjects[$courseCode];
                }
                $row = $planByCode[$courseCode] ?? [];
                $name = mb_substr((string) ($row['course_name'] ?? $attempt['course_name'] ?? $courseCode), 0, 100);
                $subject = (object) ['subject_key' => ++$next['subject'], 'subject_code' => $courseCode, 'subject_course_year' => $curriculum->curriculum_year_short,
                    'is_latest_version' => 1, 'subject_name_th' => $name, 'subject_name_en' => $name,
                    'credit' => (int) ($row['credit'] ?? $attempt['credit'] ?? 3), 'subject_type' => null,
                    'subject_group' => $row['course_group'] ?? null, 'subject_category' => $row['course_category'] ?? null];
                $subjects[$courseCode] = $subject;
                $new['subjects'][] = (array) $subject;

                return $subject;
            };

            $stats['students']++;
            $synced[] = $key;
            $row = ['key' => $key, 'cohort' => $cohort, 'tcas' => $tcas, 'curriculum' => $curriculumKey, 'department' => $curriculum->department_key,
                'advisor' => $advisorKeys[$teacherId] ?? null, 'entry' => $entryBe];
            [$byTerm, $courseRows] = $this->courseRows($attempts, $row, $termKeys, $grades, $subjectFor);
            array_push($facts['course'], ...$courseRows);
            array_push($facts['snapshot'], ...$this->snapshotRows($student, $byTerm, $row, $termKeys, $standings[(int) $student->id] ?? [], (string) ($statusNames[$student->student_status_id] ?? '')));
            array_push($facts['plan'], ...$this->planRows($student, $attempts, $plan, $row, $termKeys, $grades, $subjectFor));
        }

        $stats += [
            'course_rows' => count($facts['course']), 'snapshots' => count($facts['snapshot']), 'plan_rows' => count($facts['plan']),
            'new_grades' => count($new['grades']), 'new_departments' => count($new['departments']), 'new_curricula' => count($new['curricula']),
            'new_subjects' => count($new['subjects']), 'new_advisors' => count($new['advisors']), 'new_terms' => count($new['terms']),
        ];
        if (! $dryRun) {
            $this->write($db, $new, $facts, $synced);
        }

        return $stats + ['unmatched_curricula' => array_map('strval', array_keys($unmatched))];
    }

    /**
     * The curriculum of the warehouse for a student it does not know yet: the one of the same
     * department (by name) and revision year that CMIS gives for the curriculum of the student.
     * A curriculum code listed in advisor_warehouse.curriculum_codes decides first. When the
     * warehouse has no such curriculum (or department) it is added from what CMIS says; when
     * it has more than one, the student cannot be placed.
     *
     * @param  Collection<int, object>  $curricula  gains the curriculum it adds
     * @param  Collection<int, object>  $departments  gains the department it adds
     */
    private function curriculumKeyOf(Student $student, Collection &$curricula, array &$curriculumKeys, Collection &$departments, array &$next, array &$new): ?int
    {
        $listed = config('advisor_warehouse.curriculum_codes')[$student->curriculum_code] ?? null;
        if ($listed !== null) {
            return $curriculumKeys[$listed] ?? null;
        }

        $this->cmisCurricula ??= array_column(array_filter($this->cmis->getCurriculums(), 'is_array'), null, 'id');
        $info = $this->cmisCurricula[(int) $student->curriculum_id] ?? [];
        $departmentName = trim((string) ($info['department_name_th'] ?? ''));
        $year = isset($info['revision_year']) ? (int) $info['revision_year'] + 543 : null;
        if ($departmentName === '' || $year === null) {
            return null;
        }

        $department = $departments->first(fn (object $row): bool => $row->department_name_th === $departmentName);
        if ($department === null) {
            $department = (object) ['department_key' => ++$next['department'], 'department_code' => 'D'.($info['department_id'] ?? $next['department']),
                'department_name_th' => mb_substr($departmentName, 0, 60), 'department_initials_th' => null,
                'faculty_name' => mb_substr(trim((string) preg_replace('/^คณะ/u', '', (string) ($info['faculty_name_th'] ?? ''))), 0, 60) ?: null];
            $department->department_code = mb_substr($department->department_code, 0, 10);
            $departments[$department->department_key] = $department;
            $new['departments'][] = (array) $department;
        }

        $matches = $curricula->filter(fn (object $row): bool => (int) $row->department_key === (int) $department->department_key && (int) $row->curriculum_year === $year);
        if ($matches->count() > 1) {
            return null; // two curricula of the same department and year cannot be told apart
        }
        if ($matches->count() === 1) {
            return (int) $matches->first()->curriculum_key;
        }

        $label = $department->department_initials_th ?: $department->department_name_th;
        $curriculum = (object) ['curriculum_key' => ++$next['curriculum'], 'curriculum_code' => mb_substr($department->department_code.'-'.$year, 0, 20),
            'curriculum_name_th' => mb_substr(trim((string) preg_replace('/\s*\(.*\)\s*$/u', '', (string) ($info['name_th'] ?? ''))) ?: $departmentName, 0, 150),
            'curriculum_short_name' => mb_substr($label.' '.($year % 100), 0, 50), 'curriculum_year' => $year, 'curriculum_year_short' => $year % 100,
            'duration_years' => (int) ($info['duration_years'] ?? 4) ?: 4, 'total_credits' => isset($info['total_credits_min']) ? (int) $info['total_credits_min'] : null,
            'department_key' => (int) $department->department_key];
        $curricula[$curriculum->curriculum_key] = $curriculum;
        $curriculumKeys[$curriculum->curriculum_code] = $curriculum->curriculum_key;
        $new['curricula'][] = (array) $curriculum;

        return $curriculum->curriculum_key;
    }

    /**
     * The rows of the grade scale the warehouse lacks.
     *
     * @param  array<string, int>  $keysByLetter
     * @param  array<int, string>  $lettersByKey
     * @return list<array<string, mixed>>
     */
    private function missingGrades(array $keysByLetter, array $lettersByKey): array
    {
        $rows = [];
        foreach (self::GRADE_SCALE as [$key, $letter, $point, $pass, $counts, $withdrawn]) {
            if (! isset($keysByLetter[$letter]) && ! isset($lettersByKey[$key])) {
                $rows[] = ['grade_key' => $key, 'grade_letter' => $letter, 'grade_point' => $point, 'is_pass' => $pass, 'counts_in_gpa' => $counts, 'is_withdrawn' => $withdrawn];
            }
        }

        return $rows;
    }

    /** Attempts with an 8-digit course code and a term: the only ones the warehouse can hold. */
    private function usableAttempts(array $attempts): array
    {
        $usable = array_values(array_filter($attempts, fn (array $attempt): bool => preg_match('/^\d{8}$/', (string) ($attempt['course_code'] ?? '')) === 1
            && is_numeric($attempt['academic_year'] ?? null) && is_numeric($attempt['semester_order'] ?? null)));
        usort($usable, fn (array $a, array $b): int => [$a['academic_year'], $a['semester_order']] <=> [$b['academic_year'], $b['semester_order']]);

        return $usable;
    }

    private function termRow(int $key, int $academicYear, int $semester): array
    {
        return [
            'term_key' => $key, 'academic_year' => $academicYear, 'semester' => $semester,
            'semester_name' => self::SEMESTER_NAMES[$semester] ?? (string) $semester, 'term_label' => "{$semester}/{$academicYear}",
            'term_order' => self::termOrder($academicYear * 10 + $semester),
        ];
    }

    /** The warehouse sorts a summer term before the first semester of its year. */
    private static function termOrder(int $order): int
    {
        return intdiv($order, 10) * 10 + ($order % 10 === 3 ? 0 : $order % 10);
    }

    /**
     * @return array{0: array<int, list<array>>, 1: list<array>} the grades of each term in warehouse order, and the course rows
     */
    private function courseRows(array $attempts, array $student, array $termKeys, array $grades, callable $subjectFor): array
    {
        $lastIndex = [];
        foreach ($attempts as $i => $attempt) {
            $lastIndex[$attempt['course_code']] = $i;
        }
        $seen = [];
        $byTerm = [];
        $rows = [];
        foreach ($attempts as $i => $attempt) {
            $code = (string) $attempt['course_code'];
            $seen[$code] = ($seen[$code] ?? 0) + 1;
            $order = ((int) $attempt['academic_year'] + 543) * 10 + (int) $attempt['semester_order'];
            $letter = (string) ($attempt['grade_letter'] ?? '');
            $subject = $subjectFor($code, $attempt);
            $credit = (int) ($attempt['credit'] ?? $subject->credit);
            $byTerm[$order][] = ['letter' => $letter, 'credit' => $credit, 'points' => self::GRADE_POINTS[$letter] ?? null, 'code' => $code];
            if (isset($grades[$letter])) {
                $rows["{$student['curriculum']}-{$student['key']}-{$subject->subject_key}-{$termKeys[$order]}"] = [
                    'curriculum_key' => $student['curriculum'], 'student_key' => $student['key'], 'subject_key' => $subject->subject_key,
                    'term_key' => $termKeys[$order], 'cohort_year' => $student['cohort'], 'grade_key' => $grades[$letter],
                    'credit_registered' => $credit, 'grade_point' => self::GRADE_POINTS[$letter] ?? null, 'attempt_no' => min(255, $seen[$code]),
                    'is_latest_attempt' => $lastIndex[$code] === $i ? 1 : 0,
                ];
            }
        }
        uksort($byTerm, fn ($x, $y) => self::termOrder($x) <=> self::termOrder($y));

        return [$byTerm, array_values($rows)];
    }

    private function snapshotRows(Student $student, array $byTerm, array $info, array $termKeys, array $standings, string $finalStatus): array
    {
        $lastOrder = array_key_last($byTerm);
        $cumulativeCredits = 0;
        $firstRemaining = false;
        $passed = [];
        $rows = [];
        foreach ($byTerm as $order => $list) {
            $year = intdiv($order, 10);
            $semester = $order % 10;
            $passedCredits = 0;
            $termCredits = 0;
            $points = 0.0;
            $gradedCredits = 0;
            foreach ($list as $grade) {
                $termCredits += $grade['credit'];
                if ($grade['points'] !== null) {
                    $points += $grade['points'] * $grade['credit'];
                    $gradedCredits += $grade['credit'];
                }
                if (in_array($grade['letter'], self::PASS, true) && ! isset($passed[$grade['code']])) {
                    $passed[$grade['code']] = true;
                    $passedCredits += $grade['credit'];
                }
            }
            $cumulativeCredits += $passedCredits;
            $standing = $standings[($year - 543).'-'.$semester] ?? ['plan_status' => 'unknown', 'gpax' => null];
            $gpax = $standing['gpax'] === null ? null : round($standing['gpax'], 2);
            $isLast = $order === $lastOrder;
            $registry = match (true) {
                $isLast && $finalStatus === Status::GRADUATED => 'graduated',
                $isLast && $finalStatus === Status::RETIRED => 'terminated',
                default => 'enrolled',
            };
            $tier = match (true) {
                $registry === 'terminated' || ($gpax !== null && $gpax < 1.5) => 'critical',
                $gpax === null => 'unknown',
                $gpax <= 1.75 => 'warning',
                $gpax > 3.25 => 'honors',
                default => 'normal',
            };
            $level = max(1, $year - $info['entry'] + 1);
            $remaining = 0;
            if ($registry === 'enrolled' && $level >= 5 && $semester === 1 && ! $firstRemaining) {
                $remaining = 1;
                $firstRemaining = true;
            }
            $status = in_array($standing['plan_status'], ['on_plan', 'off_plan'], true) ? $standing['plan_status'] : 'n_a';
            $rows[] = [
                'student_key' => $info['key'], 'term_key' => $termKeys[$order], 'curriculum_key' => $info['curriculum'], 'department_key' => $info['department'],
                'cohort_year' => $info['cohort'], 'advisor_key' => $info['advisor'], 'tcas_key' => $info['tcas'], 'study_year_level' => min(255, $level),
                'study_term' => $semester, 'registry_status' => $registry, 'plan_status' => $status, 'grade_tier' => $tier,
                'term_gpa' => $gradedCredits > 0 ? round($points / $gradedCredits, 2) : null, 'gpax_cumulative' => $gpax,
                'term_credits' => min(255, $termCredits), 'cumulative_credits' => min(65535, $cumulativeCredits),
                'is_enrolled' => (int) ($registry === 'enrolled'), 'is_graduated' => (int) ($registry === 'graduated'),
                'is_terminated' => (int) ($registry === 'terminated'), 'is_resigned' => 0,
                'is_on_plan' => (int) ($status === 'on_plan'), 'is_off_plan' => (int) ($status === 'off_plan'), 'is_remaining' => $remaining,
                'is_at_risk' => (int) in_array($tier, ['critical', 'warning'], true),
            ];
        }

        return $rows;
    }

    /** Every plan course due by the current (or final) study term, and whether the student passed it. */
    private function planRows(Student $student, array $attempts, array $plan, array $info, array $termKeys, array $grades, callable $subjectFor): array
    {
        $byCode = [];
        foreach ($attempts as $attempt) {
            $byCode[$attempt['course_code']][] = $attempt;
        }
        $rows = [];
        foreach ($plan as $slot) {
            $planYear = (int) $slot['plan_study_year'];
            $planSemester = (int) $slot['plan_semester_order'];
            $code = (string) ($slot['course_code'] ?? '');
            if ([$planYear, $planSemester] > [(int) $student->study_year, (int) $student->study_semester] || preg_match('/^\d{8}$/', $code) !== 1) {
                continue;
            }
            $subjectFor($code);
            $list = $byCode[$code] ?? [];
            $passed = false;
            $credit = 0;
            $points = 0.0;
            $gradedCredits = 0;
            foreach ($list as $attempt) {
                $attemptCredit = (int) ($attempt['credit'] ?? 0);
                $credit += $attemptCredit;
                $passed = $passed || in_array($attempt['grade_letter'] ?? null, self::PASS, true);
                if (isset(self::GRADE_POINTS[$attempt['grade_letter'] ?? ''])) {
                    $points += self::GRADE_POINTS[$attempt['grade_letter']] * $attemptCredit;
                    $gradedCredits += $attemptCredit;
                }
            }
            $rows["{$info['curriculum']}-{$info['key']}-{$code}"] = [
                'curriculum_key' => $info['curriculum'], 'student_key' => $info['key'], 'subject_code' => $code,
                'planned_term_key' => $termKeys[($info['entry'] + $planYear - 1) * 10 + $planSemester] ?? null,
                'planned_year' => $planYear, 'planned_semester' => $planSemester, 'cohort_year' => $info['cohort'],
                'latest_grade_key' => $list === [] ? 0 : ($grades[end($list)['grade_letter'] ?? ''] ?? 0),
                'credit_registered' => min(65535, $credit), 'weighted_grade_point' => $gradedCredits > 0 ? round($points / $gradedCredits, 2) : null,
                'attempt_count' => min(255, count($list)),
                'plan_course_status' => $passed ? 'passed' : ($list === [] ? 'not_registered' : 'failed_or_w'),
                'is_on_plan' => (int) $passed,
            ];
        }

        return array_values($rows);
    }

    /** @param list<int> $synced the warehouse keys of the students whose rows are replaced */
    private function write(ConnectionInterface $db, array $new, array $facts, array $synced): void
    {
        $insert = function (string $table, array $rows) use ($db): void {
            foreach (array_chunk($rows, 200) as $chunk) {
                $db->table($table)->insert($chunk);
            }
        };

        $db->transaction(function () use ($db, $insert, $new, $facts, $synced): void {
            foreach (array_chunk($synced, 500) as $keys) {
                foreach (['fact_student_course', 'fact_student_term_snapshot', 'fact_student_plan'] as $table) {
                    $db->table($table)->whereIn('student_key', $keys)->delete();
                }
            }
            $insert('dim_grade', $new['grades']);
            $insert('dim_department', $new['departments']);
            $insert('dim_curriculum', $new['curricula']);
            $insert('dim_advisor', $new['advisors']);
            $insert('dim_academic_term', $new['terms']);
            $insert('dim_student', $new['students']);
            $insert('dim_subject', $new['subjects']);
            $insert('fact_student_admissions', $new['admissions']);
            $insert('fact_student_course', $facts['course']);
            $insert('fact_student_term_snapshot', $facts['snapshot']);
            $insert('fact_student_plan', $facts['plan']);
        });
    }
}
