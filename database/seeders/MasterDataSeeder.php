<?php

namespace Database\Seeders;

use App\Constants\Status;
use Database\Seeders\Concerns\SeedsRows;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The starting choices of the master data an admin manages in the web app:
 * titles, admission channels, note types, relationships, student statuses and
 * sub statuses. Apart from the note types and sub statuses they match the
 * faculty's master_data_*.xlsx files, in the same order.
 *
 * A table is only filled while it is empty, so running it again never changes
 * or adds to the choices of a database that is already in use. Some names are
 * looked up by the code: the student statuses กำลังศึกษา, จบการศึกษา and
 * พ้นสภาพนิสิต, and the note type อื่นๆ.
 */
class MasterDataSeeder extends Seeder
{
    use SeedsRows;

    public function run(): void
    {
        $this->fillWhenEmpty('titles', [
            ['id' => 1, 'title_abbr_th' => 'นาย', 'title_abbr_en' => 'Mr.', 'title_name_th' => 'นาย', 'title_name_en' => 'Mister'],
            ['id' => 2, 'title_abbr_th' => 'นาง', 'title_abbr_en' => 'Mrs.', 'title_name_th' => 'นาง', 'title_name_en' => 'Mistress'],
            ['id' => 3, 'title_abbr_th' => 'น.ส.', 'title_abbr_en' => 'Miss', 'title_name_th' => 'นางสาว', 'title_name_en' => 'Miss'],
            ['id' => 4, 'title_abbr_th' => 'ศ.', 'title_abbr_en' => 'Prof.', 'title_name_th' => 'ศาสตราจารย์', 'title_name_en' => 'Professor'],
            ['id' => 5, 'title_abbr_th' => 'รศ.', 'title_abbr_en' => 'Assoc. Prof.', 'title_name_th' => 'รองศาสตราจารย์', 'title_name_en' => 'Associate Professor'],
            ['id' => 6, 'title_abbr_th' => 'ผศ.', 'title_abbr_en' => 'Asst. Prof.', 'title_name_th' => 'ผู้ช่วยศาสตราจารย์', 'title_name_en' => 'Assistant Professor'],
            ['id' => 7, 'title_abbr_th' => 'ดร.', 'title_abbr_en' => 'Dr.', 'title_name_th' => 'ดอกเตอร์', 'title_name_en' => 'Doctor'],
        ]);

        $this->fillWhenEmpty('admission_channels', $this->named('channel_name', [
            1 => 'แฟ้มสะสมผลงาน (Portfolio)',
            2 => 'รับตรงเขตพื้นที่ (Quota)',
            3 => 'รับตรงร่วมกัน (Admission)',
            4 => 'รับตรงอิสระ (Direct Admission)',
        ]));

        $this->fillWhenEmpty('note_types', $this->named('note', [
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

        $this->fillWhenEmpty('relationships', $this->named('relationship_name', [
            1 => 'บิดา',
            2 => 'มารดา',
            3 => 'บิดาเลี้ยง',
            4 => 'มารดาเลี้ยง',
            5 => 'บิดาบุญธรรม',
            6 => 'มารดาบุญธรรม',
            7 => 'ปู่',
            8 => 'ย่า',
            9 => 'ตา',
            10 => 'ยาย',
            11 => 'พี่ชาย',
            12 => 'พี่สาว',
            13 => 'ลุง',
            14 => 'ป้า',
            15 => 'น้า',
            16 => 'อา',
            17 => 'ญาติอื่น ๆ',
            18 => 'คู่สมรส',
            19 => 'ผู้ปกครองตามกฎหมาย',
            20 => 'ผู้อุปการะ',
        ]));

        // A fixed list without status or audit columns.
        if (DB::table('student_statuses')->doesntExist()) {
            DB::table('student_statuses')->insert($this->named('status_name', [
                1 => 'กำลังศึกษา',
                2 => 'จบการศึกษา',
                3 => 'พ้นสภาพนิสิต',
            ]));
        }

        // By name: a database already in use may have another id for it.
        $retiredId = DB::table('student_statuses')->where('status_name', Status::RETIRED)->value('id');

        if ($retiredId !== null) {
            $this->fillWhenEmpty('student_sub_statuses', array_map(
                fn (array $row) => [...$row, 'student_status_id' => $retiredId],
                $this->named('sub_status_name', [
                    1 => 'คัดชื่อออก',
                    2 => 'ลาออก',
                ]),
            ));
        }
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

    private function fillWhenEmpty(string $table, array $rows): void
    {
        if (DB::table($table)->exists()) {
            return;
        }

        DB::table($table)->insert(array_map(
            fn (array $row) => $this->auditRow([...$row, 'status' => 'active']),
            $rows,
        ));
    }
}
