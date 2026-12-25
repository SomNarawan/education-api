<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdvisorSummary\ShowDepartmentDashboardRequest;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorSummaryService;
use App\Services\Students\DepartmentCurriculumService;
use Illuminate\Http\JsonResponse;

class DepartmentDashboardController extends Controller
{
    public function __construct(
        private readonly AdvisorSummaryService $summary,
        private readonly AdvisorHistoryService $history,
        private readonly DepartmentCurriculumService $curricula,
    ) {}

    public function options(ShowDepartmentDashboardRequest $request): JsonResponse
    {
        [$departmentId] = $this->scope($request);

        return ApiResponse::success([
            'today' => $this->curricula->today()->toDateString(),
            'calendars' => $this->curricula->calendarTerms(),
            'curricula' => $this->curricula->curricula($departmentId),
        ]);
    }

    public function overview(ShowDepartmentDashboardRequest $request): JsonResponse
    {
        [$departmentId, $teacherId, $curriculumIds] = $this->scope($request);

        return ApiResponse::success([
            ...$this->summary->overview($teacherId, $departmentId, $curriculumIds, $this->pastTerm($request)),
            'advisors' => $this->summary->advisors($departmentId),
        ]);
    }

    public function history(ShowDepartmentDashboardRequest $request): JsonResponse
    {
        [$departmentId, $teacherId, $curriculumIds] = $this->scope($request);

        return ApiResponse::success($this->history->summarize(
            $this->summary->studentRows($teacherId, $departmentId, $curriculumIds, $this->pastTerm($request), true), includeAdvisorTrends: $teacherId === null,
            asOf: $this->pastTerm($request),
        ));
    }

    public function gpaxStudents(ShowDepartmentDashboardRequest $request, string $range): JsonResponse
    {
        [$departmentId, $teacherId, $curriculumIds] = $this->scope($request);

        return ApiResponse::success(['students' => $this->summary->gpaxStudents($teacherId, $range, $departmentId, $curriculumIds, $this->pastTerm($request))]);
    }

    public function termStudents(ShowDepartmentDashboardRequest $request, int $academicYear, int $semester): JsonResponse
    {
        [$departmentId, $teacherId, $curriculumIds] = $this->scope($request);
        $rows = $this->summary->studentRows($teacherId, $departmentId, $curriculumIds, [$academicYear, $semester]);
        $advisors = $rows->pluck('advisor_name', 'id');

        return ApiResponse::success(['students' => array_map(
            fn (array $student) => [...$student, 'advisor_name' => $student['advisor_name'] ?? $advisors[$student['id']] ?? null],
            $this->history->termStudents($rows, $academicYear, $semester, includeAdvisorTrends: $teacherId === null),
        )]);
    }

    public function missingTermStudents(ShowDepartmentDashboardRequest $request, int $academicYear, int $semester): JsonResponse
    {
        [$departmentId, $teacherId, $curriculumIds] = $this->scope($request);

        return ApiResponse::success(['students' => $this->summary->studentsWithoutResult($teacherId, $academicYear, $semester, $departmentId, $curriculumIds)]);
    }

    /** @return array{int, int}|null */
    private function pastTerm(ShowDepartmentDashboardRequest $request): ?array
    {
        $year = $request->validated('academic_year');

        return $year === null ? null : [(int) $year, (int) $request->validated('semester')];
    }

    /** @return array{int, string|null, list<int>|null} */
    private function scope(ShowDepartmentDashboardRequest $request): array
    {
        $auth = AuthContext::fromRequest($request);
        abort_unless($auth->isTeacher() && $auth->nontriId !== null && ($auth->departmentId ?? 0) > 0
            && in_array('department_head', $auth->roles, true), 403, __('errors.dashboard.department_overview_forbidden'));

        $curriculumId = $request->validated('curriculum_id');

        return [$auth->departmentId, $request->validated('teacher_id'), $this->curricula->selectedIds(
            $auth->departmentId, $request->validated('calendar'), $curriculumId === null ? null : (int) $curriculumId,
        )];
    }
}
