<?php

namespace App\Services\Students\Warehouse;

use App\Services\AcademicCalendars\AcademicCalendarPeriodResolver;
use App\Services\External\CmisService;
use App\Services\Students\DepartmentCurriculumService;

/**
 * The curricula of a department as student_dw has them. The academic calendar
 * still comes from Education: the warehouse holds no term dates.
 */
class WarehouseDepartmentCurriculumService extends DepartmentCurriculumService
{
    public function __construct(
        CmisService $cmis,
        AcademicCalendarPeriodResolver $calendars,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($cmis, $calendars);
    }

    public function curricula(int $departmentId): array
    {
        return array_map(fn (object $row): array => [
            'id' => (int) $row->curriculum_key,
            'name' => (string) $row->department_name_th,
            'revision_year' => (int) $row->curriculum_year - 543,
            'calendar' => str_contains((string) $row->curriculum_name_th, 'นานาชาติ') ? 'international' : 'thai',
        ], $this->students->curricula($departmentId));
    }
}
