<?php

namespace Tests\Concerns;

use App\Http\Controllers\Api\AdvisorSummaryController;
use App\Http\Controllers\Api\DepartmentDashboardController;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorSummaryService;
use App\Services\Students\DepartmentCurriculumService;

/**
 * Feeds the dashboard controllers from the records of Education, so that the
 * counting rules (shared with the warehouse readers) can be tested on them.
 * WarehouseDashboardTest covers what the controllers read in the application.
 */
trait ReadsEducationDashboardData
{
    protected function readDashboardsFromEducation(): void
    {
        foreach ([AdvisorSummaryController::class, DepartmentDashboardController::class] as $controller) {
            foreach ([AdvisorSummaryService::class, AdvisorHistoryService::class, DepartmentCurriculumService::class] as $service) {
                $this->app->when($controller)->needs($service)->give($service);
            }
        }
    }
}
