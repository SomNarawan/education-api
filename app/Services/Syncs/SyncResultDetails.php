<?php

namespace App\Services\Syncs;

use App\Constants\Status;
use App\Helpers\UserMessage;
use App\Models\Sync;

/**
 * Reads a saved sync run back as what was updated, what was not updated and
 * why, and what failed.
 *
 * A run is stored as its counts plus the lines written by SyncResultSummary
 * and StudyPlanSyncService. Reading those lines, rather than storing the
 * groups as well, lets runs from before this class show the same way.
 */
class SyncResultDetails
{
    public const OUTCOME_RUNNING = 'running';

    /** Finished, and something was written. */
    public const OUTCOME_UPDATED = 'updated';

    /** Nothing was written because the stored data already matched. */
    public const OUTCOME_UP_TO_DATE = 'up_to_date';

    /** Nothing was written, for some other or additional reason. */
    public const OUTCOME_NOT_UPDATED = 'not_updated';

    /** Something was written, but some items were skipped or failed. */
    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_FAILED = 'failed';

    public const UP_TO_DATE_LABEL = 'ข้อมูลเป็นปัจจุบันแล้ว';

    public const CURRICULUM_PREFIX = 'หลักสูตร: ';

    public const STUDY_PLAN_PREFIX = 'แผนการเรียน: ';

    private const NOT_UPDATED_BECAUSE = 'ไม่ได้ update เนื่องจาก';

    /**
     * @return array{outcome: string, updated: list<string>, not_updated: list<string>, failed: list<string>, notes: list<string>}
     */
    public static function describe(
        int $syncType,
        string $status,
        int $insertedCount,
        int $updatedCount,
        int $inactivatedCount,
        int $skippedCount,
        ?string $message,
    ): array {
        $groups = ['updated' => [], 'not_updated' => [], 'failed' => [], 'notes' => []];
        $isMasterData = in_array($syncType, [Sync::TYPE_SYSTEM_FACULTY, Sync::TYPE_SYSTEM_DEPARTMENT], true);

        if ($isMasterData) {
            foreach (['เพิ่ม' => $insertedCount, 'แก้ไข' => $updatedCount, 'ปิดใช้งาน' => $inactivatedCount] as $action => $count) {
                if ($count > 0) {
                    $groups['updated'][] = "{$action} ".number_format($count).' รายการ';
                }
            }
        }

        foreach (preg_split('/\R/u', (string) $message) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $described = match ($syncType) {
                Sync::TYPE_STUDY_PLAN => self::studyPlanLine($line, $updatedCount, $skippedCount),
                Sync::TYPE_ACADEMIC_CALENDAR => self::calendarLine($line),
                default => self::skippedLine($line, ''),
            };
            [$group, $text] = $described ?? self::otherLine($line, $status);

            if ($text !== null) {
                $groups[$group][] = $text;
            }
        }

        if ($isMasterData && $status !== Status::RUNNING && array_filter($groups) === []) {
            $groups[$status === Status::FAILED ? 'failed' : 'not_updated'][] = match (true) {
                $status === Status::FAILED => 'ไม่มีบันทึกสาเหตุ',
                $skippedCount > 0 => number_format($skippedCount).' รายการ: ไม่ได้ update (ไม่มีบันทึกสาเหตุ)',
                default => self::NOT_UPDATED_BECAUSE.'ไม่พบข้อมูลจากระบบต้นทาง',
            };
        }

        return ['outcome' => self::outcome($status, $groups), ...$groups];
    }

    /**
     * A line the summaries did not write: on a failed run, the error that
     * stopped it. Runs from before UserMessage may hold a technical one.
     *
     * @return array{0: string, 1: string}
     */
    private static function otherLine(string $line, string $status): array
    {
        if ($status !== Status::FAILED) {
            return ['notes', $line];
        }

        return ['failed', UserMessage::isForUsers($line) ? $line : __('errors.sync.unexpected')];
    }

    private static function outcome(string $status, array $groups): string
    {
        return match (true) {
            $status === Status::RUNNING => self::OUTCOME_RUNNING,
            $status === Status::FAILED => self::OUTCOME_FAILED,
            $groups['updated'] !== [] => $status === Status::PARTIAL_SUCCESS
                ? self::OUTCOME_PARTIAL
                : self::OUTCOME_UPDATED,
            $status === Status::SUCCESS && str_contains(
                implode("\n", $groups['not_updated']),
                self::NOT_UPDATED_BECAUSE.self::UP_TO_DATE_LABEL
            ) => self::OUTCOME_UP_TO_DATE,
            default => self::OUTCOME_NOT_UPDATED,
        };
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function skippedLine(string $line, string $itemPrefix): ?array
    {
        return preg_match('/^ข้าม \((.+)\): (.+)$/u', $line, $matches) === 1
            ? ['not_updated', $itemPrefix.$matches[2].': '.self::NOT_UPDATED_BECAUSE.$matches[1]]
            : null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function calendarLine(string $line): ?array
    {
        if (preg_match('/^(เพิ่ม|อัปเดต): (.+)$/u', $line, $matches) === 1) {
            $action = $matches[1] === 'เพิ่ม' ? 'เพิ่ม' : 'แก้ไข';

            return ['updated', "{$action}ปีการศึกษา {$matches[2]}"];
        }

        return self::skippedLine($line, 'ปีการศึกษา ');
    }

    /**
     * @return array{0: string, 1: string|null}|null
     */
    private static function studyPlanLine(string $line, int $updatedCount, int $failedCount): ?array
    {
        if (str_starts_with($line, self::CURRICULUM_PREFIX) || str_starts_with($line, self::STUDY_PLAN_PREFIX)) {
            return ['notes', $line];
        }

        if (preg_match('/^(รายวิชาในแผน|โครงสร้างหลักสูตร): (มีการเปลี่ยนแปลง|เป็นปัจจุบันแล้ว)$/u', $line, $matches) === 1) {
            return $matches[2] === 'มีการเปลี่ยนแปลง'
                ? ['updated', $matches[1]]
                : ['not_updated', "{$matches[1]}: ".self::NOT_UPDATED_BECAUSE.self::UP_TO_DATE_LABEL];
        }

        if ($line === 'ไม่ต้องอัปเดตข้อมูลนิสิต') {
            return ['not_updated', 'ข้อมูลนิสิต: '.self::NOT_UPDATED_BECAUSE.'แผนการเรียนไม่มีการเปลี่ยนแปลง'];
        }

        if (preg_match('/^อัปเดตข้อมูลนิสิต: (.+)$/u', $line, $matches) === 1) {
            return match (true) {
                $updatedCount > 0 => ['updated', "ข้อมูลนิสิต {$matches[1]}"],
                // Every student failed; the line that follows says so.
                $failedCount > 0 => ['updated', null],
                default => ['not_updated', 'ข้อมูลนิสิต: '.self::NOT_UPDATED_BECAUSE.'ไม่มีนิสิตในแผนนี้'],
            };
        }

        return preg_match('/^อัปเดตไม่สำเร็จ: (.+)$/u', $line, $matches) === 1
            ? ['failed', "ข้อมูลนิสิต {$matches[1]}"]
            : null;
    }
}
