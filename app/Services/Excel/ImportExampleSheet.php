<?php

namespace App\Services\Excel;

use Shuchkin\SimpleXLSXGen;

/**
 * The "ตัวอย่าง" sheet of an import template: filled-in example rows and how
 * to fill each column. It sits after the sheet that is imported, so the
 * examples are never read as data.
 */
final class ImportExampleSheet
{
    public const SHEET_NAME = 'ตัวอย่าง';

    /**
     * @param  string  $importSheetName  the sheet users fill in
     * @param  list<string>  $headers  column headers as in the import sheet
     * @param  list<list<string>>  $exampleRows  one value per header
     * @param  list<array{0: string, 1: bool, 2: string}>  $columnNotes  header, required, how to fill it
     * @param  list<string>  $generalNotes  notes shown above the column table
     */
    public static function rows(
        string $importSheetName,
        array $headers,
        array $exampleRows,
        array $columnNotes,
        array $generalNotes = [],
    ): array {
        $rows = [
            ['<b>ตัวอย่างการกรอกข้อมูล</b>'],
            ["ระบบนำเข้าเฉพาะชีต {$importSheetName} ชีตนี้เป็นตัวอย่าง ไม่ถูกนำเข้า กรุณากรอกข้อมูลจริงที่ชีต {$importSheetName}"],
            [],
            array_map(fn (string $header): string => self::headerCell($header), $headers),
            ...array_map(
                fn (array $row): array => array_map(fn (string $value): string => SimpleXLSXGen::raw($value), $row),
                $exampleRows,
            ),
            [],
            ['<b>วิธีกรอกแต่ละคอลัมน์</b>'],
        ];

        foreach ($generalNotes as $note) {
            $rows[] = [$note];
        }

        $rows[] = array_map(fn (string $header): string => self::headerCell($header), ['คอลัมน์', 'ต้องกรอก', 'วิธีกรอก']);

        foreach ($columnNotes as [$header, $required, $howTo]) {
            $rows[] = [$header, $required ? 'ต้องกรอก' : 'ไม่บังคับ', $howTo];
        }

        return $rows;
    }

    private static function headerCell(string $value): string
    {
        return "<style bgcolor=\"#FFF2CC\" color=\"#000000\" border=\"#000000\"><b><center>{$value}</center></b></style>";
    }
}
