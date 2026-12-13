<?php

namespace App\Services\Students\Import;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shuchkin\SimpleXLSXGen;

/**
 * Writes the result workbook returned after an import: a Success sheet with
 * the rows saved and what was done with each (a new student, an update, or
 * an update that moved the student), and a Fail sheet with the rest and why
 * they failed.
 */
class StudentImportResultWriter
{
    /**
     * @return string path on the local disk
     */
    public function write(int $importId, array $successRows, array $failedRows): string
    {
        $workbook = new SimpleXLSXGen;
        $workbook
            ->setDefaultFont('Tahoma')
            ->setDefaultFontSize(11);

        $workbook
            ->addSheet([...StudentImportLayout::headerRows('#B6D7A8', 'สิ่งที่ทำ'), ...$this->excelRows($successRows)], 'Success')
            ->setColWidth('A:S', 18)
            ->setColWidth('T', 60)
            ->freezePanes('A3');
        StudentImportLayout::mergeGroupHeaders($workbook);

        $workbook
            ->addSheet([...StudentImportLayout::headerRows('#F4CCCC', 'สาเหตุที่ไม่สำเร็จ'), ...$this->excelRows($failedRows)], 'Fail')
            ->setColWidth('A:S', 18)
            ->setColWidth('T', 60)
            ->freezePanes('A3');
        StudentImportLayout::mergeGroupHeaders($workbook);

        $path = "imports/students/{$importId}/result.xlsx";
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));

        if (! $workbook->saveAs($disk->path($path))) {
            throw new RuntimeException(__('errors.import.student_result_create_failed'));
        }

        return $path;
    }

    private function excelRows(array $rows): array
    {
        return array_map(
            fn (array $row) => array_map(
                fn (mixed $value) => SimpleXLSXGen::raw((string) $value),
                $row,
            ),
            $rows,
        );
    }
}
