<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dw\DwAdvisorExportRequest;
use App\Http\Requests\Dw\DwCurriculumExportRequest;
use App\Http\Requests\Dw\DwIncrementalExportRequest;
use App\Services\Dw\DwDimensionExportService;
use App\Services\Dw\DwFactExportService;
use App\Services\Dw\DwMetadataService;
use Illuminate\Http\JsonResponse;

class DwExportController extends Controller
{
    public function __construct(
        private readonly DwMetadataService $metadata,
        private readonly DwDimensionExportService $dimensions,
        private readonly DwFactExportService $facts,
    ) {}

    public function syncMetadata(): JsonResponse
    {
        return ApiResponse::success($this->metadata->summary(), 'OK');
    }

    public function departments(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->departments(), 'OK');
    }

    public function curriculums(DwCurriculumExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->dimensions->curriculums($request->includeCmis()),
            'OK',
        );
    }

    public function academicTerms(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->academicTerms(), 'OK');
    }

    public function schools(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->schools(), 'OK');
    }

    public function admissionChannels(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->admissionChannels(), 'OK');
    }

    public function advisors(DwAdvisorExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->dimensions->advisors($request->includeCmis()),
            'OK',
        );
    }

    public function subjects(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->subjects(), 'OK');
    }

    public function planSlots(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->planSlots(), 'OK');
    }

    public function grades(): JsonResponse
    {
        return ApiResponse::success($this->dimensions->grades(), 'OK');
    }

    public function students(DwIncrementalExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->facts->students(
                $request->afterId(),
                $request->perPage(),
                $request->updatedSince(),
                $request->includeDeleted(),
            ),
            'OK',
        );
    }

    public function studentCourses(DwIncrementalExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->facts->studentCourses(
                $request->afterId(),
                $request->perPage(),
                $request->updatedSince(),
                $request->includeDeleted(),
            ),
            'OK',
        );
    }

    public function studentTermSnapshots(DwIncrementalExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->facts->studentTermSnapshots(
                $request->afterId(),
                $request->perPage(),
                $request->updatedSince(),
                $request->includeDeleted(),
            ),
            'OK',
        );
    }

    public function studentPlanFulfillments(DwIncrementalExportRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->facts->studentPlanFulfillments(
                $request->afterId(),
                $request->perPage(),
                $request->updatedSince(),
                $request->includeDeleted(),
            ),
            'OK',
        );
    }
}
