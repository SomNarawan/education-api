<?php

namespace App\Services\Grades;

use App\Constants\StudySemester;
use App\Services\Excel\ImportExampleSheet;
use App\Services\Excel\XlsxDataValidationWriter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shuchkin\SimpleXLSXGen;

/**
 * Builds the grade import template: the empty Sheet1 with its headers, a
 * Master Data sheet that feeds the drop-down lists and an example sheet. The
 * reader takes the first sheet, so Sheet1 stays first and the example last.
 */
class GradeImportTemplate
{
    public const IMPORT_SHEET_NAME = 'Sheet1';

    private const MASTER_DATA_SHEET_NAME = 'Master Data';

    private const DATA_LAST_ROW = 1001;

    /** Headers the reader knows (see GradeImportFileReader::HEADER_ALIASES). */
    private const HEADERS = ['รหัสนิสิต', 'รหัสวิชา', 'ประเภท', 'เกรด', 'ปี', 'เทอม'];

    /** The registration types: C counts its credits, A (audit) does not. */
    private const REGISTRATION_TYPES = ['C', 'A'];

    public function __construct(
        private readonly XlsxDataValidationWriter $dataValidationWriter,
    ) {}

    /**
     * @return string absolute path of the new workbook
     */
    public function create(): string
    {
        $masterData = [
            'grade_semesters' => array_column(StudySemester::options(), 'name_th'),
            'grade_registration_types' => self::REGISTRATION_TYPES,
            'grade_letters' => GradeImportFileReader::gradeLetters(),
        ];
        $workbook = new SimpleXLSXGen;
        $workbook
            ->setDefaultFont('Tahoma')
            ->setDefaultFontSize(11);
        $workbook
            ->addSheet([array_map(fn (string $header): string => $this->headerCell($header), self::HEADERS)], self::IMPORT_SHEET_NAME)
            ->setColWidth('A:F', 16)
            ->freezePanes('A2');
        $workbook
            ->addSheet($this->masterDataRows($masterData), self::MASTER_DATA_SHEET_NAME)
            ->setColWidth('A:C', 16)
            ->freezePanes('A2');
        $workbook
            ->addSheet(ImportExampleSheet::rows(
                self::IMPORT_SHEET_NAME,
                self::HEADERS,
                $this->exampleRows(),
                $this->columnNotes(),
                ['หลักสูตรเลือกในหน้าเว็บก่อนกด Import นิสิตทุกคนในไฟล์ต้องอยู่ในหลักสูตรนั้น'],
            ), ImportExampleSheet::SHEET_NAME)
            ->setColWidth('A:F', 20);

        $path = 'imports/templates/grade-import-template-'
            .str_replace('.', '', uniqid('', true)).'.xlsx';
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));

        if (! $workbook->saveAs($disk->path($path))) {
            throw new RuntimeException(__('errors.import.grade_template_create_failed'));
        }

        $this->dataValidationWriter->apply(
            $disk->path($path),
            [
                'grade_registration_types' => $this->range('B', count($masterData['grade_registration_types'])),
                'grade_letters' => $this->range('C', count($masterData['grade_letters'])),
                'grade_semesters' => $this->range('A', count($masterData['grade_semesters'])),
            ],
            [
                'C2:C'.self::DATA_LAST_ROW => 'grade_registration_types',
                'D2:D'.self::DATA_LAST_ROW => 'grade_letters',
                'F2:F'.self::DATA_LAST_ROW => 'grade_semesters',
            ],
            // Keep the leading zero of course codes such as 01417167.
            textColumns: [1, 2],
        );

        return $disk->path($path);
    }

    /**
     * Two rows of one student entered last year (B.E.), so the example is
     * never a term that has not come yet.
     */
    private function exampleRows(): array
    {
        $year = (string) (now()->year + 543 - 1);
        $studentCode = substr($year, -2).'20500001';

        return [
            [$studentCode, '01417167', 'C', 'A', $year, StudySemester::nameTh(StudySemester::FIRST)],
            [$studentCode, '01420111', 'C', 'B+', $year, StudySemester::nameTh(StudySemester::SECOND)],
        ];
    }

    private function columnNotes(): array
    {
        return [
            ['รหัสนิสิต', true, 'ตัวเลข 10 หลัก ของนิสิตในหลักสูตรที่เลือก'],
            ['รหัสวิชา', true, 'ตัวเลข 8 หลัก เช่น 01417167'],
            ['ประเภท', true, 'C = ลงทะเบียนนับหน่วยกิต, A = ลงทะเบียนแบบ Audit (เลือกจากรายการ)'],
            ['เกรด', true, implode(', ', GradeImportFileReader::gradeLetters()).' (เลือกจากรายการ)'],
            ['ปี', true, 'ปีการศึกษา พ.ศ. 4 หลัก เช่น 2569 ต้องไม่ก่อนปีที่นิสิตเข้าศึกษา'],
            ['เทอม', true, 'ภาคต้น, ภาคปลาย หรือ ภาคฤดูร้อน (เลือกจากรายการ) ต้องไม่เกินภาคการศึกษาปัจจุบัน'],
        ];
    }

    private function masterDataRows(array $masterData): array
    {
        $rows = [['เทอม', 'ประเภท', 'เกรด']];
        $rowCount = max(array_map('count', $masterData));

        for ($index = 0; $index < $rowCount; $index++) {
            $rows[] = [
                $masterData['grade_semesters'][$index] ?? '',
                $masterData['grade_registration_types'][$index] ?? '',
                $masterData['grade_letters'][$index] ?? '',
            ];
        }

        return $rows;
    }

    private function range(string $column, int $count): string
    {
        $lastRow = $count + 1;

        return "'".self::MASTER_DATA_SHEET_NAME."'!\${$column}\$2:\${$column}\${$lastRow}";
    }

    private function headerCell(string $value): string
    {
        return "<style bgcolor=\"#D9EAF7\" color=\"#000000\" border=\"#000000\"><b><center>{$value}</center></b></style>";
    }
}
