<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Helpers\UserMessage;
use App\Http\Controllers\Controller;
use App\Services\External\CmisService;
use App\Services\Students\AdvisorWarehouseBacklog;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AdvisorDashboardController extends Controller
{
    public function prerequisites(Request $request, CmisService $cmis): JsonResponse
    {
        if (! in_array($request->attributes->get('jwt_claims', [])['current_role'] ?? null, ['teacher', 'admin'], true)) {
            return ApiResponse::error(__('errors.auth.teacher_admin_only'), 403);
        }

        $validated = $request->validate([
            'subject_ids' => ['required', 'array', 'min:1', 'max:100'],
            'subject_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);

        try {
            return ApiResponse::success($cmis->getSubjectPrerequisites(array_map('intval', $validated['subject_ids'])));
        } catch (RuntimeException) {
            return ApiResponse::error(UserMessage::external('cmis', 'unreachable'), 503, code: 'CMIS_UNAVAILABLE');
        }
    }

    public function sourceStatus(Request $request, CmisService $cmis): JsonResponse
    {
        $role = $request->attributes->get('jwt_claims', [])['current_role'] ?? null;
        if (! in_array($role, ['teacher', 'admin'], true)) {
            return ApiResponse::error(__('errors.auth.teacher_admin_only'), 403);
        }

        return ApiResponse::success([
            'status' => $cmis->prerequisitesStatus(),
        ]);
    }

    public function warehouseBacklog(Request $request, AdvisorWarehouseBacklog $warehouse): JsonResponse
    {
        $validated = $request->validate(['scope' => ['sometimes', 'in:advisor,department']]);
        $scope = $validated['scope'] ?? 'advisor';
        $claims = $request->attributes->get('jwt_claims', []);
        $teacherId = $claims['nontri_id'] ?? null;
        if (($claims['current_role'] ?? null) !== 'teacher' || ! is_string($teacherId) || $teacherId === '') {
            return ApiResponse::error(__('errors.auth.teacher_admin_only'), 403);
        }

        $department = null;
        if ($scope === 'department') {
            $department = filter_var($claims['department_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($department === false || ! in_array('department_head', (array) ($claims['role'] ?? []), true)) {
                return ApiResponse::error(__('errors.dashboard.department_report_forbidden'), 403);
            }

        }

        if (! config('database.connections.advisor_dw.host')) {
            return ApiResponse::error(__('errors.dashboard.warehouse_not_configured'), 503);
        }

        try {
            return ApiResponse::success(['scope' => $scope, ...$warehouse->summarize($scope === 'advisor' ? $teacherId : null, $department)]);
        } catch (QueryException) {
            return ApiResponse::error(__('errors.dashboard.warehouse_query_failed'), 503);
        }
    }
}
