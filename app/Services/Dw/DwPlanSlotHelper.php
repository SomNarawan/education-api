<?php

namespace App\Services\Dw;

use App\Services\Grades\Generation\GradeValues;
use App\Services\Grades\Generation\PlanSlots;

final class DwPlanSlotHelper
{
    public const SLOT_FIXED = 'fixed';

    public const SLOT_ELECTIVE = 'elective';

    public const SLOT_FREE_ELECTIVE = 'free_elective';

    public const SLOT_HOURS = 'hours';

    public static function sourceSlotId(array $slot): ?int
    {
        $raw = $slot['curriculum_plan_structure_term_item_id'] ?? null;

        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    public static function slotCode(array $slot): string
    {
        $code = GradeValues::normalizeCode($slot['course_code'] ?? '');
        $ascii = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $code) ?? '';
        $ascii = trim($ascii);

        if ($ascii === '') {
            return 'SLOT';
        }

        return substr($ascii, 0, 64);
    }

    public static function sourceSlotKey(int $studyPlanId, array $slot, int $originalIndex): string
    {
        $sourceSlotId = self::sourceSlotId($slot);

        if ($sourceSlotId !== null) {
            return "{$studyPlanId}:item:{$sourceSlotId}";
        }

        $slotCode = self::slotCode($slot);
        $raw = "{$studyPlanId}:idx:{$originalIndex}:{$slotCode}";
        $ascii = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $raw) ?? $raw;

        return substr($ascii, 0, 80);
    }

    public static function slotType(array $slot): string
    {
        if (($slot['credit_unit'] ?? 'credits') === 'hours') {
            return self::SLOT_HOURS;
        }

        $slotCode = self::slotCode($slot);

        if (PlanSlots::isFixed($slot) && preg_match('/^\d{8}$/', $slotCode) === 1) {
            return self::SLOT_FIXED;
        }

        $categoryCode = strtoupper(trim((string) ($slot['course_category_code'] ?? '')));
        $category = (string) ($slot['course_category'] ?? '');

        if (
            $slotCode === 'FREE'
            || $categoryCode === 'FREE'
            || str_contains($slotCode, 'FREE-ELECTIVE')
            || str_contains($category, 'เลือกเสรี')
        ) {
            return self::SLOT_FREE_ELECTIVE;
        }

        return self::SLOT_ELECTIVE;
    }

    public static function subjectCode(array $slot): ?string
    {
        $code = GradeValues::normalizeCode($slot['course_code'] ?? '');

        if (PlanSlots::isFixed($slot) && preg_match('/^\d{8}$/', $code) === 1) {
            return $code;
        }

        return null;
    }

    /**
     * Attaches stable DW slot metadata before any sorting takes place.
     *
     * @return list<array<string, mixed>>
     */
    public static function annotateSlots(int $studyPlanId, array $planRows): array
    {
        $annotated = [];

        foreach (array_values($planRows) as $originalIndex => $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $annotated[] = [
                ...$slot,
                '_orig_index' => $originalIndex,
                '_source_slot_id' => self::sourceSlotId($slot),
                '_source_slot_key' => self::sourceSlotKey($studyPlanId, $slot, $originalIndex),
                '_slot_type' => self::slotType($slot),
                '_slot_code' => self::slotCode($slot),
                '_subject_code' => self::subjectCode($slot),
            ];
        }

        return $annotated;
    }

    /**
     * Sorts annotated slots chronologically so earlier terms fill shared
     * elective/free-elective pools before later terms.
     *
     * @param  list<array<string, mixed>>  $annotatedRows
     * @return list<array<string, mixed>>
     */
    public static function sortSlotsForAllocation(array $annotatedRows): array
    {
        $sorted = array_values($annotatedRows);

        usort($sorted, static function (array $left, array $right): int {
            $leftYear = isset($left['plan_study_year']) && is_numeric($left['plan_study_year'])
                ? (int) $left['plan_study_year']
                : PHP_INT_MAX;
            $rightYear = isset($right['plan_study_year']) && is_numeric($right['plan_study_year'])
                ? (int) $right['plan_study_year']
                : PHP_INT_MAX;

            $leftSem = isset($left['plan_semester_order']) && is_numeric($left['plan_semester_order'])
                ? (int) $left['plan_semester_order']
                : PHP_INT_MAX;
            $rightSem = isset($right['plan_semester_order']) && is_numeric($right['plan_semester_order'])
                ? (int) $right['plan_semester_order']
                : PHP_INT_MAX;

            return [$leftYear, $leftSem, (int) ($left['_orig_index'] ?? 0)]
                <=> [$rightYear, $rightSem, (int) ($right['_orig_index'] ?? 0)];
        });

        return $sorted;
    }
}
