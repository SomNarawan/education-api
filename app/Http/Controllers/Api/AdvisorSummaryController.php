<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdvisorSummary\ShowAdvisorSummaryRequest;
use App\Services\Students\AdvisorHistoryService;
use App\Services\Students\AdvisorSummaryService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class AdvisorSummaryController extends Controller
{
    public function __construct(
        private readonly AdvisorSummaryService $summary,
        private readonly AdvisorHistoryService $history,
    ) {}

    /**
     * API: GET /api/students/advisor-summary[?teacher_id={nontri_id}]
     *
     * Counts of the advisees now. A teacher always gets their own students (the
     * query is ignored). An admin gets the list of advisors and the summary of
     * the chosen one, the first advisor of the list when none is chosen.
     */
    public function overview(ShowAdvisorSummaryRequest $request): JsonResponse
    {
        $advisor = $this->advisorOf($request);
        if ($advisor instanceof JsonResponse) {
            return $advisor;
        }

        [$teacherId, $advisors] = $advisor;
        $data = $this->summary->overview($teacherId);

        if ($advisors !== null) {
            $data['advisors'] = $advisors;
        }

        return ApiResponse::success($data, __('success.advisor_summary.loaded'));
    }

    public function gpaxStudents(ShowAdvisorSummaryRequest $request, string $range): JsonResponse
    {
        $advisor = $this->advisorOf($request);
        if ($advisor instanceof JsonResponse) {
            return $advisor;
        }

        return ApiResponse::success(
            ['students' => $this->summary->gpaxStudents($advisor[0], $range)],
            __('success.advisor_summary.loaded')
        );
    }

    /** API: GET /api/students/advisor-summary/history — GPA by study year and plan status counts per term. */
    public function history(ShowAdvisorSummaryRequest $request): JsonResponse
    {
        $advisor = $this->advisorOf($request);
        if ($advisor instanceof JsonResponse) {
            return $advisor;
        }

        return ApiResponse::success(
            $this->history->summarize($this->summary->studentRows($advisor[0], history: true)),
            __('success.advisor_summary.loaded')
        );
    }

    /** API: GET /api/students/advisor-summary/history/{academicYear}/{semester} — the students of one term. */
    public function termStudents(ShowAdvisorSummaryRequest $request, int $academicYear, int $semester): JsonResponse
    {
        $advisor = $this->advisorOf($request);
        if ($advisor instanceof JsonResponse) {
            return $advisor;
        }

        return ApiResponse::success(
            ['students' => $this->history->termStudents($this->summary->studentRows($advisor[0], asOf: [$academicYear, $semester]), $academicYear, $semester)],
            __('success.advisor_summary.loaded')
        );
    }

    /** API: GET /api/students/advisor-summary/history/{academicYear}/{semester}/missing — studying students without a result in the term. */
    public function missingTermStudents(ShowAdvisorSummaryRequest $request, int $academicYear, int $semester): JsonResponse
    {
        $advisor = $this->advisorOf($request);
        if ($advisor instanceof JsonResponse) {
            return $advisor;
        }

        return ApiResponse::success(
            ['students' => $this->summary->studentsWithoutResult($advisor[0], $academicYear, $semester)],
            __('success.advisor_summary.loaded')
        );
    }

    /**
     * @return array{0: string|null, 1: list<array<string, mixed>>|null}|JsonResponse
     */
    private function advisorOf(ShowAdvisorSummaryRequest $request): array|JsonResponse
    {
        $validated = $request->validated();
        $auth = AuthContext::fromRequest($request);

        if ($auth->isAdmin()) {
            $advisors = $this->summary->advisors();

            return [$validated['teacher_id'] ?? ($advisors[0]['teacher_id'] ?? null), $advisors];
        }

        if ($auth->isTeacher()) {
            if ($auth->nontriId === null) {
                return ApiResponse::error(
                    __('errors.auth.nontri_id_missing'),
                    Response::HTTP_FORBIDDEN
                );
            }

            return [$auth->nontriId, null];
        }

        return ApiResponse::error(
            __('errors.auth.teacher_admin_only'),
            Response::HTTP_FORBIDDEN
        );
    }
}
