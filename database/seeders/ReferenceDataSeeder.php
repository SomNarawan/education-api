<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\SeedsRows;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data the app relies on and nobody edits: Thai provinces, districts and
 * subdistricts, and the sync and import types the code looks up by name.
 *
 * Safe to run again: rows are matched by id, missing ones are added and
 * changed ones are put back. The address data lives in database/data/*.csv.
 */
class ReferenceDataSeeder extends Seeder
{
    use SeedsRows;

    public function run(): void
    {
        // Parents before children: districts and subdistricts have foreign keys.
        $this->upsertCsv('provinces', ['province_name']);
        $this->upsertCsv('districts', ['district_name', 'province_id']);
        $this->upsertCsv('subdistricts', ['subdistrict_name', 'postal_code', 'district_id']);
        $this->upsertCsv('sync_types', ['sync_type']);

        // The code finds these by `type`; an existing row keeps its status.
        DB::table('import_types')->upsert(
            [
                $this->auditRow(['id' => 1, 'type' => 'student', 'status' => 'active']),
                $this->auditRow(['id' => 2, 'type' => 'grade', 'status' => 'active']),
            ],
            ['id'],
            ['type'],
        );
    }

    /**
     * @param  list<string>  $updateColumns
     */
    private function upsertCsv(string $table, array $updateColumns): void
    {
        foreach (array_chunk($this->readCsv($table), 500) as $rows) {
            DB::table($table)->upsert($rows, ['id'], $updateColumns);
        }
    }
}
