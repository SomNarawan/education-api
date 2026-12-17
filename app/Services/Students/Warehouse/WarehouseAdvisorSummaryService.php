<?php

namespace App\Services\Students\Warehouse;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Students\AdvisorSummaryService;
use Illuminate\Support\Collection;

/** The counts of the dashboards, for the students of student_dw. */
class WarehouseAdvisorSummaryService extends AdvisorSummaryService
{
    public function __construct(
        LocalJsonFileStore $jsonFiles,
        private readonly WarehouseAdvisorHistoryService $warehouseHistory,
        private readonly WarehouseStudents $students,
    ) {
        parent::__construct($jsonFiles, $warehouseHistory);
    }

    public function advisors(?int $departmentId = null): array
    {
        return $this->students->advisors($departmentId);
    }

    public function studentRows(?string $teacherId, ?int $departmentId = null, ?array $curriculumIds = null): Collection
    {
        return $this->students->rows($teacherId, $departmentId, $curriculumIds);
    }

    protected function teacherName(string $teacherId, ?int $departmentId): ?string
    {
        return $this->students->teacherName($teacherId);
    }

    protected function pendingCoursesOf(int $studentId, string $studentCode, int $studyPlanId): ?array
    {
        return $this->warehouseHistory->currentAssessment($studentId);
    }

    protected function planStatusOf(?array $pending): string
    {
        return in_array($pending['status'] ?? null, [self::PLAN_ON, self::PLAN_OFF], true) ? $pending['status'] : self::PLAN_UNKNOWN;
    }
}
