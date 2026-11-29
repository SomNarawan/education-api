<?php

namespace App\Http\Controllers\Api;

use App\Auth\StudentAccess;
use App\Constants\HttpStatus;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Students\StudentAcademicOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use JsonException;

class StudentJsonDataController extends Controller
{
    public function __construct(
        private readonly StudentAcademicOverviewService $academicOverview,
        private readonly LocalJsonFileStore $jsonFiles,
        private readonly StudentAccess $access,
    ) {}

    /**
     * API: GET /api/students/{id}/academic-overview
     */
    public function academicOverview(int $id): JsonResponse
    {
        $student = Student::query()->find($id);

        if ($student === null) {
            return ApiResponse::error(__('errors.student.not_found'), HttpStatus::NOT_FOUND['code']);
        }

        $this->access->authorizeView($student);

        try {
            $data = $this->academicOverview->get($student);
        } catch (JsonException $exception) {
            return ApiResponse::error(
                __('errors.student.academic_overview_invalid'),
                HttpStatus::INTERNAL_SERVER_ERROR['code'],
                ['section' => $exception->getMessage()],
            );
        }

        return ApiResponse::success($data, __('success.student.academic_overview_loaded'));
    }

    /**
     * API: GET /api/students/{id}/unattempted-courses
     */
    public function unattemptedCourses(int $id): JsonResponse
    {
        $student = Student::query()->find($id);

        if ($student === null) {
            return ApiResponse::error(__('errors.student.not_found'), HttpStatus::NOT_FOUND['code']);
        }

        $this->access->authorizeView($student);

        try {
            $data = $this->academicOverview->unattemptedCourses($student);
        } catch (JsonException $exception) {
            return ApiResponse::error(
                __('errors.student.unattempted_courses_invalid'),
                HttpStatus::INTERNAL_SERVER_ERROR['code'],
                ['section' => $exception->getMessage()],
            );
        }

        return ApiResponse::success($data, __('success.student.unattempted_courses_loaded'));
    }

    /**
     * API: GET /api/students/{studentCode}/enrollments
     */
    public function enrollments(string $studentCode): JsonResponse
    {
        $this->access->authorizeViewByCode($studentCode);

        $path = "data/enrollments/{$studentCode}.json";

        try {
            $enrollment = $this->jsonFiles->read($path);
        } catch (JsonException) {
            return ApiResponse::error(
                __('errors.student.enrollment_invalid'),
                HttpStatus::INTERNAL_SERVER_ERROR['code']
            );
        }

        if ($enrollment === null) {
            return ApiResponse::error(__('errors.student.enrollment_not_found'), HttpStatus::NOT_FOUND['code']);
        }

        return ApiResponse::success([
            'student_code' => $studentCode,
            'enrollment' => $enrollment,
        ], __('success.student.enrollment_loaded'));
    }

    /**
     * API: GET /api/students/{studentCode}/enrollment-statuses
     */
    public function enrollmentStatuses(string $studentCode): JsonResponse
    {
        $this->access->authorizeViewByCode($studentCode);

        return $this->loadBundle(
            $studentCode,
            [
                'enrollment_not_pass' => "data/enrollments_not_pass/{$studentCode}.json",
                'enrollment_pass' => "data/enrollments_pass/{$studentCode}.json",
                'enrollment_over' => "data/enrollments_over/{$studentCode}.json",
            ],
            __('errors.student.enrollment_status_not_found'),
            __('success.student.enrollment_statuses_loaded'),
        );
    }

    /**
     * API: GET /api/students/{studentCode}/performance-summary
     */
    public function performanceSummary(string $studentCode): JsonResponse
    {
        $this->access->authorizeViewByCode($studentCode);

        $groupFiles = array_values(array_filter(
            Storage::disk('local')->files('data/graph/by_group'),
            fn (string $path) => preg_match(
                '/\/'.preg_quote($studentCode, '/').'_(\d+)\.json$/',
                $path,
            ) === 1,
        ));
        usort($groupFiles, 'strnatcasecmp');
        $groupSections = [];

        foreach ($groupFiles as $index => $path) {
            $groupSections['group_'.($index + 1)] = $path;
        }

        return $this->loadBundle(
            $studentCode,
            [
                'by_credit' => "data/graph/by_credit/{$studentCode}.json",
                'by_group' => $groupSections,
                'by_semester' => "data/graph/by_semester/{$studentCode}.json",
            ],
            __('errors.student.graph_not_found'),
            __('success.student.graph_loaded'),
        );
    }

    /**
     * @param  array<string, string|array<string, string>>  $sections
     */
    private function loadBundle(
        string $studentCode,
        array $sections,
        string $notFoundMessage,
        string $successMessage,
    ): JsonResponse {
        $data = ['student_code' => $studentCode];
        $missingSections = [];
        $loadedFiles = 0;

        try {
            foreach ($sections as $section => $path) {
                if (is_array($path)) {
                    $data[$section] = [];

                    foreach ($path as $childSection => $childPath) {
                        $fullSection = "{$section}.{$childSection}";
                        [$data[$section][$childSection], $loaded] = $this->readOptionalJson(
                            $childPath,
                            $fullSection,
                            $missingSections,
                        );
                        $loadedFiles += (int) $loaded;
                    }

                    continue;
                }

                [$data[$section], $loaded] = $this->readOptionalJson(
                    $path,
                    $section,
                    $missingSections,
                );
                $loadedFiles += (int) $loaded;
            }
        } catch (JsonException $exception) {
            return ApiResponse::error(
                __('errors.student.json_invalid'),
                HttpStatus::INTERNAL_SERVER_ERROR['code'],
                ['section' => $exception->getMessage()],
            );
        }

        if ($loadedFiles === 0) {
            return ApiResponse::error($notFoundMessage, HttpStatus::NOT_FOUND['code']);
        }

        $data['missing_sections'] = $missingSections;

        return ApiResponse::success($data, $successMessage);
    }

    /**
     * @param  array<int, string>  $missingSections
     * @return array{0: array<mixed>, 1: bool}
     *
     * @throws JsonException
     */
    private function readOptionalJson(
        string $path,
        string $section,
        array &$missingSections,
    ): array {
        try {
            $payload = $this->jsonFiles->read($path);
        } catch (JsonException) {
            throw new JsonException($section);
        }

        if ($payload === null) {
            $missingSections[] = $section;

            return [[], false];
        }

        return [$payload, true];
    }
}
