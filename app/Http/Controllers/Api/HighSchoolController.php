<?php

namespace App\Http\Controllers\Api;

use App\Constants\Status;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\HighSchool\HighSchoolWriteRequest;
use App\Http\Requests\HighSchool\UpdateHighSchoolStatusRequest;
use App\Http\Responses\HighSchoolListResponse;
use App\Http\Responses\HighSchoolResponse;
use App\Models\HighSchool;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class HighSchoolController extends Controller
{
    /**
     * API: GET /api/high-schools
     */
    public function index(): JsonResponse
    {
        $items = HighSchool::query()
            ->select([
                'id',
                'school_name',
                'created_by',
                'created_at',
                'updated_by',
                'updated_at',
                'status',
            ])
            ->orderBy('school_name')
            ->orderBy('id')
            ->get();

        return ApiResponse::success(
            HighSchoolListResponse::collection($items)->resolve(),
            __('success.high_school.list_loaded')
        );
    }

    /**
     * API: GET /api/high-schools/{id}
     */
    public function show(int $id): JsonResponse
    {
        $highSchool = HighSchool::query()
            ->with('subdistrict.district.province')
            ->find($id);

        if ($highSchool === null) {
            return ApiResponse::error(__('errors.high_school.not_found'), Response::HTTP_NOT_FOUND);
        }

        return ApiResponse::success(
            (new HighSchoolResponse($highSchool))->resolve(),
            __('success.high_school.loaded')
        );
    }

    /**
     * API: POST /api/high-schools
     */
    public function store(HighSchoolWriteRequest $request): JsonResponse
    {
        $actor = $this->actorFromJwt($request);

        if ($actor === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $highSchool = HighSchool::query()->create([
            ...$request->validated(),
            'status' => Status::ACTIVE,
            'created_by' => $actor,
            'updated_by' => $actor,
        ]);

        $highSchool->load('subdistrict.district.province');

        return ApiResponse::success(
            (new HighSchoolResponse($highSchool))->resolve(),
            __('success.high_school.created'),
            Response::HTTP_CREATED
        );
    }

    /**
     * API: PUT /api/high-schools/{id}
     */
    public function update(HighSchoolWriteRequest $request, int $id): JsonResponse
    {
        $highSchool = HighSchool::query()->find($id);

        if ($highSchool === null) {
            return ApiResponse::error(__('errors.high_school.not_found'), Response::HTTP_NOT_FOUND);
        }

        $actor = $this->actorFromJwt($request);

        if ($actor === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $highSchool->update([
            ...$request->validated(),
            'updated_by' => $actor,
        ]);

        $highSchool->refresh()->load('subdistrict.district.province');

        return ApiResponse::success(
            (new HighSchoolResponse($highSchool))->resolve(),
            __('success.high_school.updated')
        );
    }

    /**
     * API: PATCH /api/high-schools/{id}/status
     */
    public function updateStatus(UpdateHighSchoolStatusRequest $request, int $id): JsonResponse
    {
        $highSchool = HighSchool::query()->find($id);

        if ($highSchool === null) {
            return ApiResponse::error(__('errors.high_school.not_found'), Response::HTTP_NOT_FOUND);
        }

        $actor = $this->actorFromJwt($request);

        if ($actor === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $highSchool->update([
            ...$request->validated(),
            'updated_by' => $actor,
        ]);

        $highSchool->refresh()->load('subdistrict.district.province');

        return ApiResponse::success(
            (new HighSchoolResponse($highSchool))->resolve(),
            __('success.high_school.status_updated')
        );
    }
}
