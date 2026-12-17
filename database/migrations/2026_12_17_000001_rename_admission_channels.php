<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives databases seeded before MasterDataSeeder changed the new channel names.
 * Rows an admin has renamed are left alone, and a fresh database has no rows yet.
 */
return new class extends Migration
{
    private const NAMES = [
        1 => ['Portfolio', 'แฟ้มสะสมผลงาน (Portfolio)'],
        2 => ['โควตา', 'รับตรงเขตพื้นที่ (Quota)'],
        3 => ['รับตรงร่วมกัน', 'รับตรงร่วมกัน (Admission)'],
        4 => ['Admission', 'รับตรงอิสระ (Direct Admission)'],
    ];

    public function up(): void
    {
        foreach (self::NAMES as $id => [$old, $new]) {
            $this->rename($id, $old, $new);
        }
    }

    public function down(): void
    {
        foreach (self::NAMES as $id => [$old, $new]) {
            $this->rename($id, $new, $old);
        }
    }

    private function rename(int $id, string $from, string $to): void
    {
        DB::table('admission_channels')
            ->where('id', $id)
            ->where('channel_name', $from)
            ->update(['channel_name' => $to, 'updated_at' => now(), 'updated_by' => 'system']);
    }
};
