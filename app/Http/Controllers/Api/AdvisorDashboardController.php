<?php

namespace App\Http\Controllers\Api;

use App\Constants\Status;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\External\CmisService;
use App\Services\Students\AdvisorWarehouseBacklog;
use App\Services\Students\AdvisorWarehouseSync;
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
            return ApiResponse::error('เชื่อมต่อ CMIS ไม่ได้', 503, code: 'CMIS_UNAVAILABLE');
        }
    }

    public function sourceStatus(Request $request, string $source, CmisService $cmis, AdvisorWarehouseBacklog $warehouse): JsonResponse
    {
        $role = $request->attributes->get('jwt_claims', [])['current_role'] ?? null;
        if (! in_array($role, ['teacher', 'admin'], true)) {
            return ApiResponse::error(__('errors.auth.teacher_admin_only'), 403);
        }

        return ApiResponse::success([
            'status' => $source === 'cmis' ? $cmis->prerequisitesStatus() : $warehouse->sourceStatus(),
        ]);
    }

    public function warehouseSync(Request $request, AdvisorWarehouseSync $sync): JsonResponse
    {
        try {
            $status = $request->isMethod('POST') ? $sync->requestUpdate() : $sync->status();

            return ApiResponse::success([
                'status' => $status,
            ], status: in_array($status, ['queued', 'running'], true) ? 202 : 200);
        } catch (RuntimeException) {
            return ApiResponse::error('ขออัปเดตฐานข้อมูลรายงานไม่สำเร็จ', 503, code: 'ADVISOR_SYNC_UNAVAILABLE');
        }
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

        $students = Student::query()->whereIn('student_status_id', function ($query): void {
            $query->select('id')->from('student_statuses')->where('status_name', Status::STUDYING);
        });
        if ($scope === 'department') {
            $department = filter_var($claims['department_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($department === false || ! in_array('department_head', (array) ($claims['role'] ?? []), true)) {
                return ApiResponse::error('บัญชีนี้ไม่มีสิทธิ์ดูรายงานของภาควิชา', 403);
            }

            $students->where('system_department_id', $department);
        } else {
            $students->where('teacher_id', $teacherId);
        }

        if (! config('database.connections.advisor_dw.host')) {
            return ApiResponse::error('ยังไม่ได้เชื่อมต่อฐานข้อมูลรายงาน', 503);
        }

        try {
            $codes = $students->distinct()->pluck('student_code')->map(fn ($code) => (string) $code)->all();

            return ApiResponse::success(['scope' => $scope, ...$warehouse->summarize($codes)]);
        } catch (QueryException) {
            return ApiResponse::error('โหลดข้อมูลจากฐานรายงานไม่สำเร็จ', 503);
        }
    }
}
