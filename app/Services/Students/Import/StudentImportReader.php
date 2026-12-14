<?php

namespace App\Services\Students\Import;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Shuchkin\SimpleXLSX;

/**
 * Reads the student rows of an uploaded import file after checking its
 * sheet and headers.
 */
class StudentImportReader
{
    /**
     * Non-blank data rows as trimmed strings, one per column, keyed by their
     * zero-based row index in the sheet.
     *
     * @return array<int, list<string>>
     *
     * @throws ValidationException when the file, sheet or headers are wrong or no row has data
     */
    public function dataRows(UploadedFile $file): array
    {
        $rows = $this->readRows($file);
        $this->validateHeaders($rows);

        $dataRows = array_filter(
            array_map(fn (array $row) => $this->sourceRow($row), array_slice($rows, 2, null, true)),
            fn (array $row) => ! $this->isEmptyRow($row),
        );

        if ($dataRows === []) {
            throw ValidationException::withMessages([
                'file' => __('errors.import.student_data_missing'),
            ]);
        }

        return $dataRows;
    }

    private function readRows(UploadedFile $file): array
    {
        $xlsx = SimpleXLSX::parse($file->getRealPath());

        if ($xlsx === false) {
            Log::warning('Student import file could not be read as xlsx', ['error' => SimpleXLSX::parseError()]);

            throw ValidationException::withMessages([
                'file' => __('errors.import.student_file_unreadable'),
            ]);
        }

        $sheetIndex = array_search(StudentImportLayout::IMPORT_SHEET_NAME, $xlsx->sheetNames(), true);

        if ($sheetIndex === false) {
            throw ValidationException::withMessages([
                'file' => __('errors.import.student_sheet_missing', [
                    'sheet' => StudentImportLayout::IMPORT_SHEET_NAME,
                ]),
            ]);
        }

        return $xlsx->rows($sheetIndex);
    }

    private function validateHeaders(array $rows): void
    {
        if (! isset($rows[0], $rows[1])) {
            throw ValidationException::withMessages([
                'file' => __('errors.import.student_header_missing', [
                    'sheet' => StudentImportLayout::IMPORT_SHEET_NAME,
                ]),
            ]);
        }

        // Columns after the template's last one are never read (sourceRow()
        // drops them), so a note column added at the end does not fail the file.
        $actualHeaders = array_map(
            fn (mixed $header) => rtrim(trim((string) $header), '*'),
            array_slice($rows[1], 0, count(StudentImportLayout::HEADERS)),
        );

        if ($actualHeaders !== StudentImportLayout::HEADERS) {
            throw ValidationException::withMessages([
                'file' => __('errors.import.student_header_invalid'),
            ]);
        }
    }

    private function sourceRow(array $row): array
    {
        $columnCount = count(StudentImportLayout::HEADERS);
        $row = array_slice(array_pad($row, $columnCount, ''), 0, $columnCount);

        return array_map(fn (mixed $value) => $value === null ? '' : trim((string) $value), $row);
    }

    private function isEmptyRow(array $row): bool
    {
        return collect($row)->every(fn (string $value) => $value === '');
    }
}
