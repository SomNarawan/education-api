<?php

namespace App\Http\Controllers\Api;

use App\Constants\Status;
use App\Exceptions\StudyPlanSyncException;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\StudyPlan\SyncStudyPlanRequest;
use App\Http\Requests\Sync\ListSyncHistoryRequest;
use App\Http\Requests\Sync\ListSyncsRequest;
use App\Http\Responses\SyncResponse;
use App\Models\Sync;
use App\Models\SyncType;
use App\Services\External\CmisRequestException;
use App\Services\StudyPlans\StudyPlanSyncService;
use App\Services\SystemMasterData\SystemMasterDataSyncService;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SyncController extends Controller
{
    /**
     * API: GET /api/syncs
     *
     * The latest run of each sync type.
     */
    public function index(ListSyncsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $latestSyncIds = Sync::query()
            ->selectRaw('sync_type, MAX(id) AS latest_sync_id')
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status'])
            )
            ->groupBy('sync_type');

        $items = SyncType::query()
            ->whereIn('sync_types.id', [
                Sync::TYPE_SYSTEM_FACULTY,
                Sync::TYPE_SYSTEM_DEPARTMENT,
                Sync::TYPE_ACADEMIC_CALENDAR,
                Sync::TYPE_STUDY_PLAN,
            ])
            ->leftJoinSub(
                $latestSyncIds,
                'latest_syncs',
                fn (JoinClause $join) => $join->on(
                    'sync_types.id',
                    '=',
                    'latest_syncs.sync_type'
                )
            )
            ->leftJoin('syncs', 'syncs.id', '=', 'latest_syncs.latest_sync_id')
            ->when(
                isset($validated['sync_type']),
                fn ($query) => $query->where('sync_types.id', $validated['sync_type'])
            )
            ->when(
                isset($validated['status']),
                fn ($query) => $query->whereNotNull('syncs.id')
            )
            ->select([
                'syncs.id',
                'sync_types.id AS sync_type',
                'sync_types.sync_type AS sync_type_name',
                'syncs.inserted_count',
                'syncs.updated_count',
                'syncs.inactivated_count',
                'syncs.skipped_count',
                'syncs.status',
                'syncs.error_message',
                'syncs.created_at',
                'syncs.created_by',
                'syncs.updated_at',
                'syncs.updated_by',
            ])
            // Joined columns are not cast: without this the times leave as
            // bare UTC strings that browsers read as local time.
            ->withCasts(['created_at' => 'datetime', 'updated_at' => 'datetime'])
            ->orderBy('sync_types.id')
            ->get();

        return ApiResponse::success(
            SyncResponse::collection($items),
            __('success.sync.history_loaded')
        );
    }

    /**
     * API: GET /api/syncs/history
     *
     * Every run, newest first.
     */
    public function history(ListSyncHistoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $runs = Sync::query()
            ->join('sync_types', 'sync_types.id', '=', 'syncs.sync_type')
            ->select('syncs.*', 'sync_types.sync_type AS sync_type_name')
            ->when(
                isset($validated['sync_type']),
                fn ($query) => $query->where('syncs.sync_type', $validated['sync_type'])
            )
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('syncs.status', $validated['status'])
            )
            ->orderByDesc('syncs.id')
            ->paginate($request->integer('per_page', 20));

        return ApiResponse::success([
            'items' => SyncResponse::collection($runs->items()),
            'pagination' => [
                'current_page' => $runs->currentPage(),
                'last_page' => $runs->lastPage(),
                'per_page' => $runs->perPage(),
                'total' => $runs->total(),
            ],
        ], __('success.sync.history_loaded'));
    }

    /**
     * API: POST /api/system-faculties/sync
     */
    public function systemFaculties(
        Request $request,
        SystemMasterDataSyncService $syncService
    ): JsonResponse {
        return $this->runSystemSync(
            $request,
            $syncService,
            Sync::TYPE_SYSTEM_FACULTY
        );
    }

    /**
     * API: POST /api/system-departments/sync
     */
    public function systemDepartments(
        Request $request,
        SystemMasterDataSyncService $syncService
    ): JsonResponse {
        return $this->runSystemSync(
            $request,
            $syncService,
            Sync::TYPE_SYSTEM_DEPARTMENT
        );
    }

    /**
     * API: POST /api/study-plans/sync
     */
    public function studyPlan(
        SyncStudyPlanRequest $request,
        StudyPlanSyncService $syncService
    ): JsonResponse {
        try {
            $actor = $this->actorFromJwt($request) ?? 'system';
            $sync = $syncService->sync(
                (int) $request->validated('curriculum_id'),
                (int) $request->validated('study_plan_id'),
                $actor
            );

            // The run itself finished; its status says how the students went.
            return ApiResponse::success(
                new SyncResponse($sync),
                __(match ($sync->status) {
                    Status::PARTIAL_SUCCESS => 'success.sync.partially_completed',
                    Status::FAILED => 'success.sync.not_completed',
                    default => 'success.sync.completed',
                })
            );
        } catch (StudyPlanSyncException $exception) {
            return ApiResponse::error(
                $exception->getMessage(),
                Response::HTTP_CONFLICT
            );
        } catch (Throwable $exception) {
            report($exception);

            return ApiResponse::error(
                __($this->causedByCmis($exception)
                    ? 'errors.sync.study_plan_cmis_failed'
                    : 'errors.sync.study_plan_failed'),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    private function causedByCmis(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof CmisRequestException) {
                return true;
            }
        }

        return false;
    }

    private function runSystemSync(
        Request $request,
        SystemMasterDataSyncService $syncService,
        int $syncType
    ): JsonResponse {
        try {
            $actor = $this->actorFromJwt($request) ?? 'system';
            $sync = $syncService->sync($syncType, $actor);

            return ApiResponse::success(
                new SyncResponse($sync),
                __('success.sync.completed')
            );
        } catch (Throwable $exception) {
            report($exception);

            return ApiResponse::error(
                __('errors.sync.master_data_failed'),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
}
