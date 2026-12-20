<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\SeedsRows;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The starting list of high schools, from the faculty's
 * master_data_schools.xlsx (database/data/high_schools.csv).
 *
 * Needs the subdistricts of ReferenceDataSeeder. Like MasterDataSeeder it only
 * fills an empty table: admins manage the schools in the web app afterwards.
 */
class HighSchoolSeeder extends Seeder
{
    use SeedsRows;

    public function run(): void
    {
        if (DB::table('high_schools')->exists()) {
            return;
        }

        $rows = array_map(
            fn (array $row) => $this->auditRow([...$row, 'status' => 'active']),
            $this->readCsv('high_schools'),
        );

        // One transaction, so a failure cannot leave a part that blocks a rerun.
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('high_schools')->insert($chunk);
            }
        });
    }
}
