<?php

namespace App\Providers;

use App\Auth\AuthContext;
use App\Contracts\CmisApi;
use App\Http\Controllers\Api\AdvisorSummaryController;
use App\Http\Controllers\Api\DepartmentDashboardController;
use App\Services\External\CmisService;
use App\Services\Health\QueueWorkerHeartbeat;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorSummaryService;
use App\Services\Students\DepartmentCurriculumService;
use App\Services\Students\Warehouse\WarehouseAdvisorHistoryService;
use App\Services\Students\Warehouse\WarehouseAdvisorSummaryService;
use App\Services\Students\Warehouse\WarehouseDepartmentCurriculumService;
use App\Services\Students\Warehouse\WarehouseStudents;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CmisApi::class, CmisService::class);

        // The advisor and department dashboards read student_dw. Everything else,
        // including the sync that fills the warehouse, keeps reading Education.
        $this->app->scoped(WarehouseStudents::class);
        foreach ([AdvisorSummaryController::class, DepartmentDashboardController::class] as $controller) {
            $this->app->when($controller)->needs(AdvisorSummaryService::class)->give(WarehouseAdvisorSummaryService::class);
            $this->app->when($controller)->needs(AdvisorHistoryService::class)->give(WarehouseAdvisorHistoryService::class);
        }
        $this->app->when(DepartmentDashboardController::class)->needs(DepartmentCurriculumService::class)->give(WarehouseDepartmentCurriculumService::class);

        // Read from the current request each time: AuthenticateJwt sets it
        // after the container may already have been asked for one.
        $this->app->bind(AuthContext::class, fn ($app) => AuthContext::fromRequest($app['request']));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Off unless LOG_QUERIES=true. Bindings are never logged: they hold
        // students' ID card numbers, phone numbers and names.
        if (config('logging.log_queries')) {
            DB::listen(fn (QueryExecuted $query) => Log::debug('SQL', [
                'sql' => $query->sql,
                'time_ms' => $query->time,
            ]));
        }

        Event::listen(DiagnosingHealth::class, function (): void {
            DB::connection()->getPdo();
        });

        // Fired on every queue:work loop; /api/health reads it to see the worker is alive.
        Event::listen(Looping::class, function (): void {
            QueueWorkerHeartbeat::beat();
        });
    }
}
