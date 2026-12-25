<?php

use App\Http\Controllers\Api\AcademicCalendarController;
use App\Http\Controllers\Api\AdmissionChannelController;
use App\Http\Controllers\Api\AdvisorDashboardController;
use App\Http\Controllers\Api\AdvisorSummaryController;
use App\Http\Controllers\Api\CurriculumCategoryController;
use App\Http\Controllers\Api\DataImportController;
use App\Http\Controllers\Api\DepartmentDashboardController;
use App\Http\Controllers\Api\DwExportController;
use App\Http\Controllers\Api\GradeCalculationController;
use App\Http\Controllers\Api\GradeImportController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\HighSchoolController;
use App\Http\Controllers\Api\ListOfValueController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NoteController;
use App\Http\Controllers\Api\NoteTypeController;
use App\Http\Controllers\Api\PortalAuthController;
use App\Http\Controllers\Api\PortalMainStudentController;
use App\Http\Controllers\Api\RelationshipController;
use App\Http\Controllers\Api\StudentAcademicPeriodSyncController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentGradeController;
use App\Http\Controllers\Api\StudentImportController;
use App\Http\Controllers\Api\StudentJsonDataController;
use App\Http\Controllers\Api\StudentStatusController;
use App\Http\Controllers\Api\StudentSubStatusController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\SystemDepartmentController;
use App\Http\Controllers\Api\SystemFacultyController;
use App\Http\Controllers\Api\TitleController;
use App\Http\Controllers\MockLoginController;
use App\Http\Middleware\AuthenticateDwApiKey;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\AuthenticatePortalMainApiKey;
use App\Services\Students\AdvisorSummaryService;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->withoutMiddleware(AuthenticateJwt::class);

Route::prefix('auth')->group(function (): void {
    Route::post('/portal-login', [PortalAuthController::class, 'login'])
        ->withoutMiddleware(AuthenticateJwt::class)
        ->middleware('throttle:10,1');
    Route::post('/logout', [PortalAuthController::class, 'logout']);
});

// Development sign-in; 404 unless config/mock_login.php enables it.
Route::prefix('mock-login')->withoutMiddleware(AuthenticateJwt::class)->middleware('mock_login')->group(function (): void {
    Route::get('/search', [MockLoginController::class, 'search'])->middleware('mock_login:staff');
    Route::get('/students/search', [MockLoginController::class, 'searchStudents']);
    Route::get('/system-teacher/{nontriId}', [MockLoginController::class, 'issueSystemTeacher'])->middleware('mock_login:staff');
    Route::get('/student/{studentCode}', [MockLoginController::class, 'issueStudent'])
        ->whereNumber('studentCode');
});

Route::prefix('portal-main-student')
    ->withoutMiddleware(AuthenticateJwt::class)
    ->middleware(AuthenticatePortalMainApiKey::class)
    ->group(function (): void {
        Route::get('/check-user/{nontriId}', [PortalMainStudentController::class, 'checkUser']);
        Route::get('/get-user-data-by-nontri/{nontriId}', [PortalMainStudentController::class, 'getUserDataByNontri']);
        Route::post('/get-user-data-list-by-nontri', [PortalMainStudentController::class, 'getUserDataListByNontri']);
        Route::get('/search-nontri-by-any', [PortalMainStudentController::class, 'searchNontriByAny']);
        Route::get('/search-nontri', [PortalMainStudentController::class, 'searchNontri']);
    });

Route::prefix('dw/v1')
    ->withoutMiddleware(AuthenticateJwt::class)
    ->middleware(AuthenticateDwApiKey::class)
    ->group(function (): void {
        Route::get('/sync-metadata', [DwExportController::class, 'syncMetadata']);
        Route::get('/departments', [DwExportController::class, 'departments']);
        Route::get('/curriculums', [DwExportController::class, 'curriculums']);
        Route::get('/academic-terms', [DwExportController::class, 'academicTerms']);
        Route::get('/schools', [DwExportController::class, 'schools']);
        Route::get('/admission-channels', [DwExportController::class, 'admissionChannels']);
        Route::get('/advisors', [DwExportController::class, 'advisors']);
        Route::get('/subjects', [DwExportController::class, 'subjects']);
        Route::get('/plan-slots', [DwExportController::class, 'planSlots']);
        Route::get('/grades', [DwExportController::class, 'grades']);
        Route::get('/students', [DwExportController::class, 'students']);
        Route::get('/student-courses', [DwExportController::class, 'studentCourses']);
        Route::get('/student-term-snapshots', [DwExportController::class, 'studentTermSnapshots']);
        Route::get('/student-plan-fulfillments', [DwExportController::class, 'studentPlanFulfillments']);
    });

Route::get('/me', [MeController::class, 'show']);

Route::get('/list-of-values/{type}', [ListOfValueController::class, 'index']);

$masterDataRoutes = [
    'titles' => TitleController::class,
    'admission-channels' => AdmissionChannelController::class,
    'high-schools' => HighSchoolController::class,
    'relationships' => RelationshipController::class,
    'student-sub-statuses' => StudentSubStatusController::class,
    'note-types' => NoteTypeController::class,
];

foreach ($masterDataRoutes as $prefix => $controller) {
    Route::prefix($prefix)->group(function () use ($controller): void {
        // Reads stay open to teachers: their pages use them as dropdown options.
        Route::get('/', [$controller, 'index']);
        Route::get('/{id}', [$controller, 'show'])->whereNumber('id');

        Route::middleware('role:admin')->group(function () use ($controller): void {
            Route::post('/', [$controller, 'store']);
            Route::match(['put', 'patch'], '/{id}', [$controller, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [$controller, 'updateStatus'])->whereNumber('id');
        });
    });
}

// Read only: the code relies on the main statuses, so admins manage what is
// under them (student-sub-statuses) instead.
Route::get('/student-statuses', [StudentStatusController::class, 'index']);
Route::get('/student-statuses/{id}', [StudentStatusController::class, 'show'])->whereNumber('id');

Route::get('/curriculum-categories', [CurriculumCategoryController::class, 'index']);

Route::middleware('role:admin')->group(function (): void {
    Route::get('/imports', [DataImportController::class, 'index']);
    Route::get('/imports/{id}/result', [DataImportController::class, 'downloadResult'])->whereNumber('id');
    Route::get('/grades/import/template', [GradeImportController::class, 'downloadTemplate']);
    Route::post('/grades/import', GradeImportController::class);
});

Route::get('/grade-calculations', [GradeCalculationController::class, 'index']);
Route::get('/grade-calculations/latest', [GradeCalculationController::class, 'latest']);
Route::post('/grade-calculations', [GradeCalculationController::class, 'store']);

Route::prefix('students')->group(function (): void {
    Route::get('/', [StudentController::class, 'index']);
    Route::get('/advisor-dashboard/source-status/cmis', [AdvisorDashboardController::class, 'sourceStatus']);
    Route::post('/advisor-dashboard/prerequisites', [AdvisorDashboardController::class, 'prerequisites'])
        ->middleware('throttle:30,1');
    Route::get('/advisor-dashboard/v2/course-backlog', [AdvisorDashboardController::class, 'warehouseBacklog']);
    Route::get('/advisor-summary', [AdvisorSummaryController::class, 'overview']);
    Route::get('/advisor-summary/gpax/{range}', [AdvisorSummaryController::class, 'gpaxStudents'])
        ->whereIn('range', ['honors', 'normal', 'warning', 'critical', 'unknown', AdvisorSummaryService::RANGE_HIGH, AdvisorSummaryService::RANGE_GOOD, AdvisorSummaryService::RANGE_WARNING, AdvisorSummaryService::RANGE_RISK, AdvisorSummaryService::NO_GPAX]);
    Route::get('/advisor-summary/history', [AdvisorSummaryController::class, 'history']);
    Route::get('/advisor-summary/history/{academicYear}/{semester}', [AdvisorSummaryController::class, 'termStudents'])
        ->whereNumber(['academicYear', 'semester']);
    Route::get('/advisor-summary/history/{academicYear}/{semester}/missing', [AdvisorSummaryController::class, 'missingTermStudents'])
        ->whereNumber(['academicYear', 'semester']);

    Route::prefix('department-dashboard')->controller(DepartmentDashboardController::class)->group(function (): void {
        Route::get('/', 'overview');
        Route::get('/options', 'options');
        Route::get('/gpax/{range}', 'gpaxStudents')
            ->whereIn('range', ['honors', 'normal', 'warning', 'critical', 'unknown', AdvisorSummaryService::RANGE_HIGH, AdvisorSummaryService::RANGE_GOOD, AdvisorSummaryService::RANGE_WARNING, AdvisorSummaryService::RANGE_RISK, AdvisorSummaryService::NO_GPAX]);
        Route::get('/history', 'history');
        Route::get('/history/{academicYear}/{semester}', 'termStudents')->whereNumber(['academicYear', 'semester']);
        Route::get('/history/{academicYear}/{semester}/missing', 'missingTermStudents')->whereNumber(['academicYear', 'semester']);
    });

    Route::get('/{id}/academic-overview', [StudentJsonDataController::class, 'academicOverview'])
        ->whereNumber('id');
    Route::get('/{id}/unattempted-courses', [StudentJsonDataController::class, 'unattemptedCourses'])
        ->whereNumber('id');
    Route::get('/{id}/enrollments', [StudentJsonDataController::class, 'enrollments'])
        ->whereNumber('id');
    Route::get('/{id}/enrollment-statuses', [StudentJsonDataController::class, 'enrollmentStatuses'])
        ->whereNumber('id');
    Route::get('/{id}/performance-summary', [StudentJsonDataController::class, 'performanceSummary'])
        ->whereNumber('id');

    Route::get('/{id}', [StudentController::class, 'show'])->whereNumber('id');

    // Students edit their own profile; teachers only view.
    Route::match(['put', 'patch'], '/{id}', [StudentController::class, 'update'])
        ->whereNumber('id')
        ->middleware('role:admin,student');

    Route::middleware('role:admin')->group(function (): void {
        Route::get('/create-form-options', [ListOfValueController::class, 'studentCreateForm']);
        Route::get('/by-advisor', [StudentController::class, 'byAdvisor']);
        Route::get('/without-advisor', [StudentController::class, 'withoutAdvisor']);
        Route::patch('/advisor', [StudentController::class, 'updateAdvisor']);
        Route::get('/import/template', [StudentImportController::class, 'downloadTemplate']);
        Route::post('/import', StudentImportController::class);
        Route::get('/{id}/grades', [StudentGradeController::class, 'index'])
            ->whereNumber('id');
        Route::delete('/{id}/grades', [StudentGradeController::class, 'reset'])
            ->whereNumber('id');
        Route::post('/', [StudentController::class, 'store']);
        Route::post('/restore', [StudentController::class, 'restore']);
        Route::delete('/{id}', [StudentController::class, 'destroy'])->whereNumber('id');
    });
});

// Notes are staff-only; the web app has no notes page for students.
Route::middleware('role:admin,teacher')->group(function (): void {
    Route::get('/notes', [NoteController::class, 'index']);
    Route::post('/notes', [NoteController::class, 'store']);
    Route::delete('/notes/{id}', [NoteController::class, 'destroy'])->whereNumber('id');
});

Route::middleware('role:admin')->group(function (): void {
    Route::get('/syncs', [SyncController::class, 'index']);
    Route::get('/syncs/history', [SyncController::class, 'history']);

    Route::prefix('student-academic-period-sync')->group(function (): void {
        Route::get('/preview', [StudentAcademicPeriodSyncController::class, 'preview']);
        Route::get('/history', [StudentAcademicPeriodSyncController::class, 'history']);
        Route::post('/', [StudentAcademicPeriodSyncController::class, 'store']);
    });

    Route::prefix('academic-calendars')->group(function (): void {
        Route::get('/', [AcademicCalendarController::class, 'index']);
        Route::post('/sync', [AcademicCalendarController::class, 'sync']);
    });

    Route::get('/system-departments/all', [SystemDepartmentController::class, 'all']);
    Route::post('/system-departments/sync', [SyncController::class, 'systemDepartments']);
    Route::get('/system-faculties/all', [SystemFacultyController::class, 'all']);
    Route::post('/system-faculties/sync', [SyncController::class, 'systemFaculties']);
    Route::post('/study-plans/sync', [SyncController::class, 'studyPlan']);
});
