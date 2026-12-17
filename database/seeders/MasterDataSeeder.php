<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The starting choices of the master data an admin manages in the web app:
 * titles, admission channels, note types, relationships and student statuses.
 *
 * Only rows whose id is not there yet are added, so running it again never
 * undoes an admin's rename or deactivation. Some names are looked up by the
 * code: the student statuses กำลังศึกษา, จบการศึกษา and พ้นสภาพนิสิต, and the
 * note type อื่นๆ.
 */
class MasterDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->insertMissing('titles', [
            ['id' => 1, 'title_abbr_th' => 'นาย', 'title_abbr_en' => 'Mr.', 'title_name_th' => 'นาย', 'title_name_en' => 'Mister'],
            ['id' => 2, 'title_abbr_th' => 'นาง', 'title_abbr_en' => 'Mrs.', 'title_name_th' => 'นาง', 'title_name_en' => 'Missus'],
            ['id' => 3, 'title_abbr_th' => 'น.ส.', 'title_abbr_en' => 'Ms.', 'title_name_th' => 'นางสาว', 'title_name_en' => 'Miss'],
            ['id' => 4, 'title_abbr_th' => 'ดร.', 'title_abbr_en' => 'Dr.', 'title_name_th' => 'ดอกเตอร์', 'title_name_en' => 'Doctor'],
            ['id' => 5, 'title_abbr_th' => 'ผศ.', 'title_abbr_en' => 'Asst. Prof.', 'title_name_th' => 'ผู้ช่วยศาสตราจารย์', 'title_name_en' => 'Assistant Professor'],
            ['id' => 6, 'title_abbr_th' => 'รศ.', 'title_abbr_en' => 'Assoc. Prof.', 'title_name_th' => 'รองศาสตราจารย์', 'title_name_en' => 'Associate Professor'],
            ['id' => 7, 'title_abbr_th' => 'ศ.', 'title_abbr_en' => 'Prof.', 'title_name_th' => 'ศาสตราจารย์', 'title_name_en' => 'Professor'],
        ]);

        $this->insertMissing('admission_channels', $this->named('channel_name', [
            1 => 'แฟ้มสะสมผลงาน (Portfolio)',
            2 => 'รับตรงเขตพื้นที่ (Quota)',
            3 => 'รับตรงร่วมกัน (Admission)',
            4 => 'รับตรงอิสระ (Direct Admission)',
        ]));

        $this->insertMissing('note_types', $this->named('note', [
            1 => 'ซึมเศร้า',
            2 => 'เครียด',
            3 => 'วิตกกังวล',
            4 => 'มีปัญหาครอบครัว',
            5 => 'ปัญหาด้านการเงิน',
            6 => 'ปัญหาการเรียน',
            7 => 'เสี่ยงลาออก',
            8 => 'ขาดเรียนบ่อย',
            9 => 'ผลการเรียนต่ำ',
            10 => 'มีปัญหาสุขภาพ',
            11 => 'ต้องการคำปรึกษา',
            12 => 'อื่นๆ',
        ]));

        $this->insertMissing('relationships', $this->named('relationship_name', [
            1 => 'บิดา',
            2 => 'มารดา',
            3 => 'ญาติ',
            4 => 'พี่สาว',
            5 => 'พี่ชาย',
        ]));

        $this->insertMissing('student_statuses', $this->named('status_name', [
            1 => 'กำลังศึกษา',
            2 => 'จบการศึกษา',
            3 => 'พ้นสภาพนิสิต',
        ]));
    }

    /**
     * @param  array<int, string>  $names  by id
     */
    private function named(string $column, array $names): array
    {
        return array_map(
            fn (int $id, string $name) => ['id' => $id, $column => $name],
            array_keys($names),
            $names,
        );
    }

    private function insertMissing(string $table, array $rows): void
    {
        DB::table($table)->insertOrIgnore(array_map(fn (array $row) => [
            ...$row,
            'status' => 'active',
            'created_at' => now(),
            'created_by' => 'system',
            'updated_at' => now(),
            'updated_by' => 'system',
        ], $rows));
    }
}
