<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdvisorSummary\ShowAdvisorSummaryRequest;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorSummaryService;
use Illuminate\Http\JsonResponse;

class DepartmentDashboardController extends Controller
{
    public function __construct(
        private readonly AdvisorSummaryService $summary,
        private readonly AdvisorHistoryService $history,
    ) {}

    public function overview(ShowAdvisorSummaryRequest $request): JsonResponse
    {
        [$departmentId, $teacherId] = $this->scope($request);

        return ApiResponse::success([
            ...$this->summary->overview($teacherId, $departmentId),
            'advisors' => $this->summary->advisors($departmentId),
        ]);
    }

    public function history(ShowAdvisorSummaryRequest $request): JsonResponse
    {
        [$departmentId, $teacherId] = $this->scope($request);

        return ApiResponse::success($this->history->summarize(
            $this->summary->studentRows($teacherId, $departmentId), includeAdvisorTrends: $teacherId === null,
        ));
    }

    public function gpaxStudents(ShowAdvisorSummaryRequest $request, string $range): JsonResponse
    {
        [$departmentId, $teacherId] = $this->scope($request);

        return ApiResponse::success(['students' => $this->summary->gpaxStudents($teacherId, $range, $departmentId)]);
    }

    public function termStudents(ShowAdvisorSummaryRequest $request, int $academicYear, int $semester): JsonResponse
    {
        [$departmentId, $teacherId] = $this->scope($request);
        $rows = $this->summary->studentRows($teacherId, $departmentId);
        $advisors = $rows->pluck('advisor_name', 'id');

        return ApiResponse::success(['students' => array_map(
            fn (array $student) => [...$student, 'advisor_name' => $advisors[$student['id']] ?? null],
            $this->history->termStudents($rows, $academicYear, $semester, includeAdvisorTrends: $teacherId === null),
        )]);
    }

    public function missingTermStudents(ShowAdvisorSummaryRequest $request, int $academicYear, int $semester): JsonResponse
    {
        [$departmentId, $teacherId] = $this->scope($request);

        return ApiResponse::success(['students' => $this->summary->studentsWithoutResult($teacherId, $academicYear, $semester, $departmentId)]);
    }

    /** @return array{int, string|null} */
    private function scope(ShowAdvisorSummaryRequest $request): array
    {
        $auth = AuthContext::fromRequest($request);
        abort_unless($auth->isTeacher() && $auth->nontriId !== null && ($auth->departmentId ?? 0) > 0
            && in_array('department_head', $auth->roles, true), 403, 'บัญชีนี้ไม่มีสิทธิ์ดูภาพรวมภาควิชา');

        return [$auth->departmentId, $request->validated('teacher_id')];
    }
}
