<?php

namespace App\Services\Students\Import;

use App\Enums\ListOfValueType;
use Shuchkin\SimpleXLSXGen;

/**
 * The layout of the student import workbook: two header rows (groups, then
 * columns) and one student per row from row 3. Shared by the template, the
 * reader and the result file.
 */
final class StudentImportLayout
{
    public const IMPORT_SHEET_NAME = 'Sheet1';

    public const MASTER_DATA_SHEET_NAME = 'Master Data';

    public const TEMPLATE_DATA_FIRST_ROW = 3;

    public const TEMPLATE_DATA_LAST_ROW = 1002;

    public const TEMPLATE_PHONE_COLUMNS = [8, 18]; // H: เบอร์โทร, R: เบอร์โทรผู้ปกครอง

    public const GROUP_HEADERS = [
        'รหัสนิสิต',
        'ข้อมูลส่วนตัว', '', '', '', '', '', '', '',
        'การเข้าเรียน',
        'อาจารย์ที่ปรึกษา',
        'ช่องทางรับเข้า',
        'โรงเรียน ม.ปลาย',
        'ผู้ปกครอง', '', '', '', '',
        'สถานะปัจจุบัน',
    ];

    public const HEADERS = [
        'รหัสนิสิต',
        'เลขบัตรประชาชน',
        'คำนำหน้า',
        'ชื่อภาษาไทย',
        'นามสกุลภาษาไทย',
        'ชื่อภาษาอังกฤษ',
        'นามสกุลภาษาอังกฤษ',
        'เบอร์โทร',
        'อีเมล',
        'ปีเข้าเรียน (พ.ศ.)',
        'อาจารย์ที่ปรึกษา',
        'ช่องทางรับเข้า',
        'โรงเรียน ม.ปลาย',
        'คำนำหน้าผู้ปกครอง',
        'ชื่อผู้ปกครอง',
        'นามสกุลผู้ปกครอง',
        'ความสัมพันธ์',
        'เบอร์โทรผู้ปกครอง',
        'สถานะปัจจุบัน',
    ];

    public const REQUIRED_HEADER_INDEXES = [
        0, 2, 3, 4, 9, 11, 18,
    ];

    public const HEADER_MERGES = [
        'B1:I1',
        'N1:R1',
    ];

    /**
     * Drop-down lists in the template: the master data sheet column holding
     * the choices and the input columns that use them.
     */
    public const TEMPLATE_MASTER_DATA = [
        'student_titles' => [
            'header' => 'คำนำหน้า',
            'type' => ListOfValueType::Titles,
            'master_column' => 'A',
            'input_columns' => ['C', 'N'],
        ],
        'student_advisors' => [
            'header' => 'อาจารย์ที่ปรึกษา',
            'type' => ListOfValueType::CurriculumPersonnel,
            'master_column' => 'B',
            'input_columns' => ['K'],
        ],
        'student_admission_channels' => [
            'header' => 'ช่องทางรับเข้า',
            'type' => ListOfValueType::AdmissionChannels,
            'master_column' => 'C',
            'input_columns' => ['L'],
        ],
        'student_high_schools' => [
            'header' => 'โรงเรียน ม.ปลาย',
            'type' => ListOfValueType::HighSchools,
            'master_column' => 'D',
            'input_columns' => ['M'],
        ],
        'student_relationships' => [
            'header' => 'ความสัมพันธ์',
            'type' => ListOfValueType::Relationships,
            'master_column' => 'E',
            'input_columns' => ['Q'],
        ],
        'student_statuses' => [
            'header' => 'สถานะปัจจุบัน',
            'type' => ListOfValueType::StudentStatuses,
            'master_column' => 'F',
            'input_columns' => ['S'],
        ],
    ];

    /**
     * The two styled header rows; the result's Fail sheet adds a reason column.
     */
    /**
     * @param  ?string  $resultHeader  the header of an extra column after the template's, under "ผลการนำเข้า"
     */
    public static function headerRows(string $backgroundColor, ?string $resultHeader = null): array
    {
        $groupHeaders = self::GROUP_HEADERS;
        $headers = self::templateHeaders();

        if ($resultHeader !== null) {
            $groupHeaders[] = 'ผลการนำเข้า';
            $headers[] = $resultHeader;
        }

        return [
            array_map(fn (string $header) => self::headerCell($header, $backgroundColor), $groupHeaders),
            array_map(fn (string $header) => self::headerCell($header, $backgroundColor), $headers),
        ];
    }

    public static function mergeGroupHeaders(SimpleXLSXGen $workbook): void
    {
        foreach (self::HEADER_MERGES as $range) {
            $workbook->mergeCells($range);
        }
    }

    /**
     * Column headers with * on the required ones.
     */
    private static function templateHeaders(): array
    {
        return array_map(
            fn (string $header, int $index) => in_array($index, self::REQUIRED_HEADER_INDEXES, true)
                ? "{$header}*"
                : $header,
            self::HEADERS,
            array_keys(self::HEADERS),
        );
    }

    private static function headerCell(string $value, string $backgroundColor): string
    {
        return "<style bgcolor=\"{$backgroundColor}\" color=\"#000000\" border=\"#000000\"><b><center>{$value}</center></b></style>";
    }
}
