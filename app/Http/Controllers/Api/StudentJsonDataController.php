<?php

namespace App\Http\Controllers\Api;

use App\Auth\StudentAccess;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use App\Services\Students\StudentAcademicOverviewService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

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
        $student = $this->visibleStudent($id);

        try {
            $data = $this->academicOverview->get($student);
        } catch (JsonException $exception) {
            return ApiResponse::error(
                __('errors.student.academic_overview_invalid'),
                Response::HTTP_INTERNAL_SERVER_ERROR,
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
        $student = $this->visibleStudent($id);

        try {
            $data = $this->academicOverview->unattemptedCourses($student);
        } catch (JsonException $exception) {
            return ApiResponse::error(
                __('errors.student.unattempted_courses_invalid'),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['section' => $exception->getMessage()],
            );
        }

        return ApiResponse::success($data, __('success.student.unattempted_courses_loaded'));
    }

    /**
     * API: GET /api/students/{id}/enrollments
     */
    public function enrollments(int $id): JsonResponse
    {
        // The data files are named by student code.
        $studentCode = $this->visibleStudent($id)->student_code;

        $path = StudentDataPaths::enrollments($studentCode);

        try {
            $enrollment = $this->jsonFiles->read($path);
        } catch (JsonException) {
            return ApiResponse::error(
                __('errors.student.enrollment_invalid'),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        if ($enrollment === null) {
            return ApiResponse::error(__('errors.student.enrollment_not_found'), Response::HTTP_NOT_FOUND);
        }

        return ApiResponse::success([
            'student_code' => $studentCode,
            'enrollment' => $enrollment,
        ], __('success.student.enrollment_loaded'));
    }

    /**
     * API: GET /api/students/{id}/enrollment-statuses
     */
    public function enrollmentStatuses(int $id): JsonResponse
    {
        // The data files are named by student code.
        $studentCode = $this->visibleStudent($id)->student_code;

        return $this->loadBundle(
            $studentCode,
            [
                'enrollment_not_pass' => StudentDataPaths::enrollmentsNotPass($studentCode),
                'enrollment_pass' => StudentDataPaths::enrollmentsPass($studentCode),
                'enrollment_over' => StudentDataPaths::enrollmentsOver($studentCode),
            ],
            __('errors.student.enrollment_status_not_found'),
            __('success.student.enrollment_statuses_loaded'),
        );
    }

    /**
     * API: GET /api/students/{id}/performance-summary
     */
    public function performanceSummary(int $id): JsonResponse
    {
        // The data files are named by student code.
        $studentCode = $this->visibleStudent($id)->student_code;

        $groupFiles = array_values(array_filter(
            $this->jsonFiles->files(StudentDataPaths::GRAPH_BY_GROUP_DIRECTORY),
            fn (string $path) => StudentDataPaths::isGraphByGroupOf($path, $studentCode),
        ));
        usort($groupFiles, 'strnatcasecmp');
        $groupSections = [];

        foreach ($groupFiles as $index => $path) {
            $groupSections['group_'.($index + 1)] = $path;
        }

        return $this->loadBundle(
            $studentCode,
            [
                'by_credit' => StudentDataPaths::graphByCredit($studentCode),
                'by_group' => $groupSections,
                'by_semester' => StudentDataPaths::graphBySemester($studentCode),
            ],
            __('errors.student.graph_not_found'),
            __('success.student.graph_loaded'),
        );
    }

    /**
     * The student, after checking the caller may see them.
     *
     * @throws HttpResponseException 404 when there is no such student, 403 when hidden
     */
    private function visibleStudent(int $id): Student
    {
        $student = Student::query()->find($id);

        if ($student === null) {
            throw new HttpResponseException(
                ApiResponse::error(__('errors.student.not_found'), Response::HTTP_NOT_FOUND)
            );
        }

        $this->access->authorizeView($student);

        return $student;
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
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['section' => $exception->getMessage()],
            );
        }

        if ($loadedFiles === 0) {
            return ApiResponse::error($notFoundMessage, Response::HTTP_NOT_FOUND);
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
