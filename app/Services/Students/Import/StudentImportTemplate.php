<?php

namespace App\Services\Students\Import;

use App\Constants\Status;
use App\Enums\ListOfValueType;
use App\Services\Excel\ImportExampleSheet;
use App\Services\Excel\XlsxDataValidationWriter;
use App\Services\ListOfValues\ListOfValueService;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shuchkin\SimpleXLSXGen;

/**
 * Builds the student import template: the empty Sheet1 with its headers, a
 * Master Data sheet that feeds the drop-down lists and an example sheet. The
 * example sheet comes last: the drop-downs are written to the first sheet and
 * only Sheet1 is imported.
 */
class StudentImportTemplate
{
    public function __construct(
        private readonly ListOfValueService $listOfValueService,
        private readonly XlsxDataValidationWriter $dataValidationWriter,
    ) {}

    /**
     * @return string absolute path of the new workbook
     */
    public function create(int $curriculumId): string
    {
        $masterData = $this->masterData($curriculumId);
        $workbook = new SimpleXLSXGen;
        $workbook
            ->setDefaultFont('Tahoma')
            ->setDefaultFontSize(11);
        $workbook
            ->addSheet(StudentImportLayout::headerRows('#D9EAF7'), StudentImportLayout::IMPORT_SHEET_NAME)
            ->setColWidth('A:S', 18)
            ->freezePanes('A3');
        StudentImportLayout::mergeGroupHeaders($workbook);
        $workbook
            ->addSheet($this->masterDataRows($masterData), StudentImportLayout::MASTER_DATA_SHEET_NAME)
            ->setColWidth('A:F', 30)
            ->freezePanes('A2');
        $workbook
            ->addSheet(ImportExampleSheet::rows(
                StudentImportLayout::IMPORT_SHEET_NAME,
                StudentImportLayout::templateHeaders(),
                $this->exampleRows($masterData),
                $this->columnNotes(),
                ['ภาควิชา หลักสูตร และแผนการเรียน เลือกในหน้าเว็บก่อนกด Import ใช้กับทุกแถวในไฟล์'],
            ), ImportExampleSheet::SHEET_NAME)
            ->setColWidth('A:S', 22);

        $path = 'imports/templates/student-import-template-'
            .str_replace('.', '', uniqid('', true)).'.xlsx';
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));

        if (! $workbook->saveAs($disk->path($path))) {
            throw new RuntimeException(__('errors.import.student_template_create_failed'));
        }

        $this->dataValidationWriter->apply(
            $disk->path($path),
            $this->namedRanges($masterData),
            $this->validations(),
            textColumns: StudentImportLayout::TEMPLATE_PHONE_COLUMNS,
        );

        return $disk->path($path);
    }

    private function masterData(int $curriculumId): array
    {
        $masterData = [];

        foreach (StudentImportLayout::TEMPLATE_MASTER_DATA as $name => $config) {
            $filters = $config['type'] === ListOfValueType::CurriculumPersonnel
                ? ['curriculum_id' => $curriculumId]
                : [];
            $masterData[$name] = $this->listOfValueService
                ->get($config['type'], $filters)
                ->map(fn (mixed $option): ?string => is_array($option)
                    && is_scalar($option['name_th'] ?? null)
                    && trim((string) $option['name_th']) !== ''
                        ? trim((string) $option['name_th'])
                        : null)
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        return $masterData;
    }

    /**
     * Two filled-in students. Drop-down columns take real choices from the
     * master data, so the example is one the import would accept.
     */
    private function exampleRows(array $masterData): array
    {
        // Last year's intake (B.E.): never later than the current year.
        $entryYear = (string) (now()->year + 543 - 1);
        $prefix = substr($entryYear, -2);
        // The preferred choice when the list has it, else the list's first.
        $choice = fn (string $name, string $preferred = ''): string => in_array($preferred, $masterData[$name], true)
            ? $preferred
            : ($masterData[$name][0] ?? '');
        $studying = $choice('student_statuses', Status::STUDYING);

        return [
            [
                "{$prefix}20500001", '1100100000001', $choice('student_titles', 'นาย'), 'สมชาย', 'ใจดี',
                'Somchai', 'Jaidee', '0812345678', 'somchai@example.com', $entryYear,
                $choice('student_advisors'), $choice('student_admission_channels'), $choice('student_high_schools'),
                $choice('student_titles', 'นาง'), 'สมศรี', 'ใจดี', $choice('student_relationships', 'มารดา'), '0898765432', $studying,
            ],
            [
                "{$prefix}20500002", '', $choice('student_titles', 'นางสาว'), 'สมหญิง', 'รักเรียน',
                '', '', '', '', $entryYear,
                '', $choice('student_admission_channels'), '',
                '', '', '', '', '', $studying,
            ],
        ];
    }

    private function columnNotes(): array
    {
        return array_map(
            fn (string $header, int $index): array => [
                $header,
                in_array($index, StudentImportLayout::REQUIRED_HEADER_INDEXES, true),
                StudentImportLayout::COLUMN_NOTES[$index],
            ],
            StudentImportLayout::HEADERS,
            array_keys(StudentImportLayout::HEADERS),
        );
    }

    private function masterDataRows(array $masterData): array
    {
        $headers = array_column(StudentImportLayout::TEMPLATE_MASTER_DATA, 'header');
        $rowCount = max(1, ...array_values(array_map('count', $masterData)));
        $rows = [$headers];

        for ($index = 0; $index < $rowCount; $index++) {
            $rows[] = array_map(
                fn (string $name): string => SimpleXLSXGen::raw(
                    $masterData[$name][$index] ?? '',
                ),
                array_keys(StudentImportLayout::TEMPLATE_MASTER_DATA),
            );
        }

        return $rows;
    }

    private function namedRanges(array $masterData): array
    {
        $ranges = [];

        foreach (StudentImportLayout::TEMPLATE_MASTER_DATA as $name => $config) {
            $lastRow = max(2, count($masterData[$name]) + 1);
            $column = $config['master_column'];
            $ranges[$name] = "'".StudentImportLayout::MASTER_DATA_SHEET_NAME."'!\${$column}\$2:\${$column}\${$lastRow}";
        }

        return $ranges;
    }

    private function validations(): array
    {
        $validations = [];
        $firstRow = StudentImportLayout::TEMPLATE_DATA_FIRST_ROW;
        $lastRow = StudentImportLayout::TEMPLATE_DATA_LAST_ROW;

        foreach (StudentImportLayout::TEMPLATE_MASTER_DATA as $name => $config) {
            foreach ($config['input_columns'] as $column) {
                $validations[$column.$firstRow.':'.$column.$lastRow] = $name;
            }
        }

        return $validations;
    }
}
