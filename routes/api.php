<?php

use App\Http\Controllers\Api\AcademicCalendarController;
use App\Http\Controllers\Api\AdmissionChannelController;
use App\Http\Controllers\Api\AdvisorDashboardController;
use App\Http\Controllers\Api\AdvisorSummaryController;
use App\Http\Controllers\Api\CurriculumCategoryController;
use App\Http\Controllers\Api\CurriculumPlanCourseController;
use App\Http\Controllers\Api\DataImportController;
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
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\SystemDepartmentController;
use App\Http\Controllers\Api\SystemFacultyController;
use App\Http\Controllers\Api\TitleController;
use App\Http\Controllers\MockLoginController;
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

Route::prefix('mock-login')->withoutMiddleware(AuthenticateJwt::class)->group(function (): void {
    Route::get('/search', [MockLoginController::class, 'search']);
    Route::get('/students/search', [MockLoginController::class, 'searchStudents']);
    Route::get('/system-teacher/{nontriId}', [MockLoginController::class, 'issueSystemTeacher']);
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

Route::get('/me', [MeController::class, 'show']);

Route::get('/list-of-values/{type}', [ListOfValueController::class, 'index']);

Route::prefix('titles')->group(function (): void {
    Route::get('/', [TitleController::class, 'index']);
    Route::post('/', [TitleController::class, 'store']);
    Route::get('/{id}', [TitleController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [TitleController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [TitleController::class, 'updateStatus'])->whereNumber('id');
});
Route::prefix('admission-channels')->group(function (): void {
    Route::get('/', [AdmissionChannelController::class, 'index']);
    Route::post('/', [AdmissionChannelController::class, 'store']);
    Route::get('/{id}', [AdmissionChannelController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [AdmissionChannelController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [AdmissionChannelController::class, 'updateStatus'])->whereNumber('id');
});
Route::prefix('high-schools')->group(function (): void {
    Route::get('/', [HighSchoolController::class, 'index']);
    Route::post('/', [HighSchoolController::class, 'store']);
    Route::get('/{id}', [HighSchoolController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [HighSchoolController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [HighSchoolController::class, 'updateStatus'])->whereNumber('id');
});
Route::prefix('relationships')->group(function (): void {
    Route::get('/', [RelationshipController::class, 'index']);
    Route::post('/', [RelationshipController::class, 'store']);
    Route::get('/{id}', [RelationshipController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [RelationshipController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [RelationshipController::class, 'updateStatus'])->whereNumber('id');
});
Route::prefix('student-statuses')->group(function (): void {
    Route::get('/', [StudentStatusController::class, 'index']);
    Route::post('/', [StudentStatusController::class, 'store']);
    Route::get('/{id}', [StudentStatusController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [StudentStatusController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [StudentStatusController::class, 'updateStatus'])->whereNumber('id');
});
Route::prefix('note-types')->group(function (): void {
    Route::get('/', [NoteTypeController::class, 'index']);
    Route::post('/', [NoteTypeController::class, 'store']);
    Route::get('/{id}', [NoteTypeController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [NoteTypeController::class, 'update'])->whereNumber('id');
    Route::patch('/{id}/status', [NoteTypeController::class, 'updateStatus'])->whereNumber('id');
});
Route::get('/curriculum-categories', [CurriculumCategoryController::class, 'index']);
Route::get('/curriculum-plan-courses', [CurriculumPlanCourseController::class, 'index']);
Route::get('/imports', [DataImportController::class, 'index']);
Route::get('/imports/{id}/result', [DataImportController::class, 'downloadResult'])->whereNumber('id');
Route::get('/grades/import/template', [GradeImportController::class, 'downloadTemplate']);
Route::post('/grades/import', GradeImportController::class);

Route::get('/grade-calculations', [GradeCalculationController::class, 'index']);
Route::get('/grade-calculations/latest', [GradeCalculationController::class, 'latest']);
Route::post('/grade-calculations', [GradeCalculationController::class, 'store']);

Route::prefix('students')->group(function (): void {
    Route::get('/', [StudentController::class, 'index']);
    Route::get('/create-form-options', [ListOfValueController::class, 'studentCreateForm']);
    Route::get('/studying', [StudentController::class, 'studying']);
    Route::get('/studying/without-advisor', [StudentController::class, 'studyingWithoutAdvisor']);
    Route::get('/advisor-dashboard/source-status/{source}', [AdvisorDashboardController::class, 'sourceStatus'])
        ->whereIn('source', ['cmis', 'warehouse']);
    Route::post('/advisor-dashboard/prerequisites', [AdvisorDashboardController::class, 'prerequisites'])
        ->middleware('throttle:30,1');
    Route::get('/advisor-dashboard/v2/course-backlog', [AdvisorDashboardController::class, 'warehouseBacklog']);
    Route::get('/advisor-summary', [AdvisorSummaryController::class, 'overview']);
    Route::get('/advisor-summary/gpax/{range}', [AdvisorSummaryController::class, 'gpaxStudents'])
        ->whereIn('range', [AdvisorSummaryService::RANGE_HIGH, AdvisorSummaryService::RANGE_GOOD, AdvisorSummaryService::RANGE_WARNING, AdvisorSummaryService::RANGE_RISK, AdvisorSummaryService::NO_GPAX]);
    Route::get('/advisor-summary/history', [AdvisorSummaryController::class, 'history']);
    Route::get('/advisor-summary/history/{academicYear}/{semester}', [AdvisorSummaryController::class, 'termStudents'])
        ->whereNumber(['academicYear', 'semester']);
    Route::patch('/advisor', [StudentController::class, 'updateAdvisor']);
    Route::get('/import/template', [StudentImportController::class, 'downloadTemplate']);
    Route::post('/import', StudentImportController::class);

    Route::get('/{id}/academic-overview', [StudentJsonDataController::class, 'academicOverview'])
        ->whereNumber('id');
    Route::get('/{id}/unattempted-courses', [StudentJsonDataController::class, 'unattemptedCourses'])
        ->whereNumber('id');
    Route::get('/{studentCode}/enrollments', [StudentJsonDataController::class, 'enrollments'])
        ->whereNumber('studentCode');
    Route::get('/{studentCode}/enrollment-statuses', [StudentJsonDataController::class, 'enrollmentStatuses'])
        ->whereNumber('studentCode');
    Route::get('/{studentCode}/performance-summary', [StudentJsonDataController::class, 'performanceSummary'])
        ->whereNumber('studentCode');
    Route::delete('/{studentCode}/grades', [StudentGradeController::class, 'reset'])
        ->whereNumber('studentCode');

    Route::post('/', [StudentController::class, 'store']);
    Route::get('/{id}', [StudentController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [StudentController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [StudentController::class, 'destroy'])->whereNumber('id');
});

Route::get('/notes', [NoteController::class, 'index']);
Route::post('/notes', [NoteController::class, 'store']);
Route::delete('/notes/{id}', [NoteController::class, 'destroy'])->whereNumber('id');

Route::get('/syncs', [SyncController::class, 'index']);

Route::prefix('student-academic-period-sync')->group(function (): void {
    Route::get('/preview', [StudentAcademicPeriodSyncController::class, 'preview']);
    Route::get('/history', [StudentAcademicPeriodSyncController::class, 'history']);
    Route::post('/', [StudentAcademicPeriodSyncController::class, 'store']);
});

Route::prefix('academic-calendars')->group(function (): void {
    Route::get('/', [AcademicCalendarController::class, 'index']);
    Route::post('/sync', [AcademicCalendarController::class, 'sync']);
});

Route::prefix('system-departments')->group(function (): void {
    Route::get('/', [SystemDepartmentController::class, 'index']);
    Route::get('/all', [SystemDepartmentController::class, 'all']);
    Route::post('/sync', [SyncController::class, 'systemDepartments']);
});

Route::prefix('system-faculties')->group(function (): void {
    Route::get('/', [SystemFacultyController::class, 'index']);
    Route::get('/all', [SystemFacultyController::class, 'all']);
    Route::post('/sync', [SyncController::class, 'systemFaculties']);
});
