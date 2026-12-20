<?php

namespace App\Services\Students\Warehouse;

use App\Contracts\CmisApi;
use App\Services\AcademicCalendars\AcademicCalendarPeriodResolver;
use App\Services\Students\DepartmentCurriculumService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The curricula of a department as student_dw has them. The academic calendar
 * still comes from Education: the warehouse holds no term dates.
 */
class WarehouseDepartmentCurriculumService extends DepartmentCurriculumService
{
    public function __construct(
        private readonly CmisApi $cmisCatalog,
        AcademicCalendarPeriodResolver $calendars,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($cmisCatalog, $calendars);
    }

    public function curricula(int $departmentId): array
    {
        $rows = $this->students->curricula($departmentId);
        $known = $rows === [] ? [] : $this->cmisCurricula();

        return array_map(fn (object $row): array => [
            'id' => (int) $row->curriculum_key,
            'name' => (string) $row->department_name_th,
            'revision_year' => (int) $row->curriculum_year - 543,
            'calendar' => $this->calendarOf($row, $known),
        ], $rows);
    }

    private function calendarOf(object $row, array $known): string
    {
        if ($row->source_plan_ids === []) {
            $exact = collect($known)->firstWhere('code', $row->curriculum_code);
            return isset($exact['is_international']) ? ($exact['is_international'] ? 'international' : 'thai') : 'unknown';
        }

        $remaining = $row->source_plan_ids;
        $flags = [];
        $candidates = collect($known)->sortByDesc(fn (array $curriculum): int =>
            (int) (($curriculum['revision_year'] ?? null) == $row->curriculum_year - 543) * 2
            + (int) (($curriculum['department_name_th'] ?? null) === $row->department_name_th));
        foreach ($candidates as $curriculum) {
            try {
                $plans = Cache::remember('department-dashboard:cmis-plans:'.(int) $curriculum['id'], now()->addMinutes(10),
                    fn (): array => $this->cmisCatalog->getCurriculumPlans((int) $curriculum['id']));
            } catch (RuntimeException $exception) {
                report($exception);
                continue;
            }
            $matched = array_intersect($remaining, array_map('intval', array_column($plans, 'id')));
            if ($matched === []) {
                continue;
            }
            if (! isset($curriculum['is_international'])) {
                return 'unknown';
            }
            $flags[] = $curriculum['is_international'] ? 'international' : 'thai';
            $remaining = array_diff($remaining, $matched);
            if ($remaining === []) {
                break;
            }
        }

        return $remaining === [] && count(array_unique($flags)) === 1 ? $flags[0] : 'unknown';
    }
}
