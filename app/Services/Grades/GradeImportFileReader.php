<?php

namespace App\Services\Grades;

use App\Constants\StudySemester;
use App\Exceptions\GradeImportRowException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Shuchkin\SimpleXLSX;

class GradeImportFileReader
{
    private const RESULT_FIELDS = [
        'student_code',
        'course_code',
        'registration_type',
        'grade_letter',
        'academic_year',
        'semester',
    ];

    private const HEADER_ALIASES = [
        'student_code' => ['STDID', 'STUDENTID', 'STUDENTCODE', 'รหัสนิสิต'],
        'course_code' => ['SUBID', 'SUBJECTID', 'COURSEID', 'COURSECODE', 'รหัสวิชา'],
        'registration_type' => ['REGISTYPE', 'REGISTRATIONTYPE', 'ENROLLMENTTYPE', 'ประเภทลงทะเบียน', 'ประเภท'],
        'section' => ['SEC', 'SECTION', 'หมู่เรียน'],
        'grade_letter' => ['GRADE', 'GRADELETTER', 'เกรด'],
        'academic_year' => ['YEAR', 'ACADEMICYEAR', 'ปีการศึกษา', 'ปี'],
        'semester' => ['SEMESTER', 'TERM', 'ภาคการศึกษา', 'เทอม'],
    ];

    private const REQUIRED_HEADERS = [
        'student_code',
        'course_code',
        'registration_type',
        'grade_letter',
        'academic_year',
        'semester',
    ];

    private const GRADE_POINTS = [
        'A' => 4.0,
        'B+' => 3.5,
        'B' => 3.0,
        'C+' => 2.5,
        'C' => 2.0,
        'D+' => 1.5,
        'D' => 1.0,
        'F' => 0.0,
    ];

    /** Grades without points: pass, not pass, satisfactory, unsatisfactory, withdrawn. */
    private const NON_POINT_GRADES = ['P', 'NP', 'S', 'U', 'W'];

    /**
     * Every grade letter a row may have.
     *
     * @return list<string>
     */
    public static function gradeLetters(): array
    {
        return [...array_keys(self::GRADE_POINTS), ...self::NON_POINT_GRADES];
    }

    public function read(string $absolutePath): array
    {
        $result = $this->readWithFailures($absolutePath);

        if ($result['failed_rows'] !== []) {
            throw new RuntimeException(implode("\n", array_column($result['failed_rows'], 'error')));
        }

        return $result['rows'];
    }

    public function readWithFailures(string $absolutePath): array
    {
        $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));

        if ($extension !== 'xlsx') {
            throw new RuntimeException(__('errors.import.file_not_xlsx'));
        }

        return $this->normalizeRows($this->readXlsx($absolutePath));
    }

    private function readXlsx(string $path): array
    {
        $xlsx = SimpleXLSX::parse($path);

        if ($xlsx === false) {
            $reason = $this->unreadableReason($path);
            Log::warning('Grade import file could not be read as xlsx', [
                'error' => SimpleXLSX::parseError(),
                'reason' => $reason,
            ]);

            throw new RuntimeException(__('errors.import.file_unreadable_with_reason', ['reason' => $reason]));
        }

        return $xlsx->rows(0);
    }

    /**
     * Why the stored upload could not be read, kept on the import so a failed
     * import can be told apart later: a file the worker cannot see, a file
     * that arrived empty or cut short, or one that is not an xlsx at all.
     * The server path is left out: the import's owner sees this text.
     */
    private function unreadableReason(string $path): string
    {
        if (! is_file($path)) {
            return __('errors.import.file_reason_missing');
        }

        $size = (int) filesize($path);

        if ($size === 0) {
            return __('errors.import.file_reason_empty');
        }

        $parserError = trim(str_replace($path, basename($path), (string) SimpleXLSX::parseError()));

        return __('errors.import.file_reason_parser', [
            'size' => number_format($size),
            'error' => $parserError !== '' ? $parserError : '-',
        ]);
    }

    private function normalizeRows(array $rows): array
    {
        [$headerIndex, $columns] = $this->findHeader($rows);
        $result = [];
        $failedRows = [];

        foreach (array_slice($rows, $headerIndex + 1, null, true) as $index => $row) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $rowNumber = $index + 1;
            $sourceRow = $this->sourceRow($row, $columns);

            try {
                $result[] = [
                    ...$this->normalizeRow($row, $columns, $rowNumber),
                    '_source_values' => $sourceRow,
                ];
            } catch (RuntimeException $exception) {
                $failedRows[] = [
                    'values' => $sourceRow,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        if ($result === [] && $failedRows === []) {
            throw new RuntimeException(__('errors.import.grade_rows_missing'));
        }

        return [
            'rows' => $result,
            'failed_rows' => $failedRows,
        ];
    }

    private function findHeader(array $rows): array
    {
        foreach (array_slice($rows, 0, 10, true) as $index => $row) {
            $normalized = array_map(fn (mixed $value) => $this->normalizeHeader($value), $row);
            $columns = [];

            foreach (self::HEADER_ALIASES as $field => $aliases) {
                foreach ($aliases as $alias) {
                    $columnIndex = array_search($this->normalizeHeader($alias), $normalized, true);

                    if ($columnIndex !== false) {
                        $columns[$field] = $columnIndex;
                        break;
                    }
                }
            }

            if (array_diff(self::REQUIRED_HEADERS, array_keys($columns)) === []) {
                return [$index, $columns];
            }
        }

        throw new RuntimeException(__('errors.import.grade_header_missing'));
    }

    private function normalizeRow(array $row, array $columns, int $rowNumber): array
    {
        $value = fn (string $field): string => array_key_exists($field, $columns)
            ? $this->cell($row[$columns[$field]] ?? null)
            : '';
        $studentCode = $this->digits($value('student_code'));
        $courseCode = $this->digits($value('course_code'));
        $grade = strtoupper($value('grade_letter'));
        $academicYear = filter_var($value('academic_year'), FILTER_VALIDATE_INT);

        if ($studentCode === '' || strlen($studentCode) > 10) {
            throw new GradeImportRowException($rowNumber, __('errors.import.grade_student_code_invalid'));
        }

        if ($courseCode === '' || strlen($courseCode) > 8) {
            throw new GradeImportRowException($rowNumber, __('errors.import.grade_course_code_invalid'));
        }

        if (! in_array($grade, self::gradeLetters(), true)) {
            throw new GradeImportRowException($rowNumber, __('errors.import.grade_letter_unsupported', ['grade' => $grade]));
        }

        if ($academicYear === false) {
            throw new GradeImportRowException($rowNumber, __('errors.import.grade_academic_year_invalid'));
        }

        [$semesterOrder, $semesterName] = $this->semester($value('semester'), $rowNumber);

        return [
            'student_code' => str_pad($studentCode, 10, '0', STR_PAD_LEFT),
            'course_code' => str_pad($courseCode, 8, '0', STR_PAD_LEFT),
            'enrollment_type' => $this->enrollmentType($value('registration_type'), $rowNumber),
            'section' => $value('section'),
            'grade_letter' => $grade,
            'grade_point' => self::GRADE_POINTS[$grade] ?? null,
            'academic_year' => $this->academicYear((int) $academicYear, $rowNumber),
            'semester_order' => $semesterOrder,
            'semester' => $semesterName,
            '_source_row' => $rowNumber,
        ];
    }

    private function sourceRow(array $row, array $columns): array
    {
        return array_map(
            fn (string $field): string => array_key_exists($field, $columns)
                ? $this->cell($row[$columns[$field]] ?? null)
                : '',
            self::RESULT_FIELDS,
        );
    }

    private function semester(string $value, int $rowNumber): array
    {
        $semester = StudySemester::fromInput($value);

        if ($semester === null) {
            throw new GradeImportRowException($rowNumber, __('errors.import.grade_semester_invalid'));
        }

        return [$semester, StudySemester::nameTh($semester)];
    }

    private function academicYear(int $year, int $rowNumber): int
    {
        if ($year >= 2400) {
            return $year - 543;
        }

        if ($year >= 1900) {
            return $year;
        }

        if ($year >= 0 && $year <= 99) {
            return $year + 1957;
        }

        throw new GradeImportRowException($rowNumber, __('errors.import.grade_academic_year_invalid'));
    }

    /**
     * C counts toward credits and GPA, A is audit. Anything else is refused:
     * a mistyped audit row would otherwise count toward GPA.
     */
    private function enrollmentType(string $value, int $rowNumber): string
    {
        return match (strtoupper(trim($value))) {
            'C', 'CREDIT' => 'credit',
            'A', 'AUDIT' => 'audit',
            default => throw new GradeImportRowException(
                $rowNumber,
                $value === ''
                    ? __('errors.import.grade_registration_type_required')
                    : __('errors.import.grade_registration_type_unsupported', ['type' => $value]),
            ),
        };
    }

    private function normalizeHeader(mixed $value): string
    {
        $header = mb_strtoupper($this->cell($value));

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $header) ?? '';
    }

    private function digits(string $value): string
    {
        $value = preg_replace('/\.0+$/', '', trim($value)) ?? '';

        return preg_match('/^\d+$/', $value) === 1 ? $value : '';
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim((string) $value, " \t\n\r\0\x0B\xEF\xBB\xBF");
    }

    private function isEmptyRow(array $row): bool
    {
        return count(array_filter($row, fn (mixed $value) => $this->cell($value) !== '')) === 0;
    }
}
