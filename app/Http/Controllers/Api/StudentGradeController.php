<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\ResetStudentGradesRequest;
use App\Models\Student;
use App\Services\Grades\StudentGradeJsonGenerator;
use App\Services\Grades\StudentGradePlanResolver;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class StudentGradeController extends Controller
{
    public function __construct(
        private readonly StudentGradePlanResolver $planResolver,
        private readonly StudentGradeJsonGenerator $generator,
    ) {}

    /**
     * API: DELETE /api/students/{id}/grades
     */
    public function reset(
        ResetStudentGradesRequest $request,
        int $id,
    ): JsonResponse {
        $student = Student::query()
            ->whereKey($id)
            ->first([
                'student_code',
                'curriculum_id',
                'study_plan_id',
                'study_year',
                'study_semester',
            ]);

        if ($student === null) {
            return ApiResponse::error(
                __('errors.student.not_found'),
                Response::HTTP_NOT_FOUND,
            );
        }

        // The grade files are named by student code.
        $studentCode = $student->student_code;
        $validated = $request->validated();
        $scope = $validated['scope'];

        if ($scope === 'all') {
            $resetCount = $this->generator->resetAll($studentCode);

            return $this->resetResponse(
                $studentCode,
                $scope,
                $resetCount,
            );
        }

        $studyYear = (int) $validated['study_year'];
        $semester = (int) $validated['semester'];

        if (! $this->isPreviousSemester($student, $studyYear, $semester)) {
            return ApiResponse::error(
                __('errors.student.previous_semester_only'),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'study_year' => [__('errors.student.previous_semester_required')],
                ],
            );
        }

        $resolvedPlan = $this->planResolver->resolve(
            $student,
            (int) $student->curriculum_id,
        );
        $resetCount = $this->generator->resetSemester(
            $studentCode,
            $studyYear,
            $semester,
            $resolvedPlan['courses'],
            $resolvedPlan['study_plan_id'],
        );

        return $this->resetResponse(
            $studentCode,
            $scope,
            $resetCount,
            $studyYear,
            $semester,
        );
    }

    private function isPreviousSemester(
        Student $student,
        int $studyYear,
        int $semester,
    ): bool {
        $currentStudyYear = (int) $student->study_year;
        $currentSemester = (int) $student->study_semester;

        if ($currentStudyYear < 1 || $currentSemester < 1 || $currentSemester > 3) {
            return false;
        }

        return $studyYear < $currentStudyYear
            || ($studyYear === $currentStudyYear && $semester < $currentSemester);
    }

    private function resetResponse(
        string $studentCode,
        string $scope,
        ?int $resetCount,
        ?int $studyYear = null,
        ?int $semester = null,
    ): JsonResponse {
        if ($resetCount === null) {
            return ApiResponse::error(
                __('errors.student.grade_data_not_found'),
                Response::HTTP_NOT_FOUND,
            );
        }

        return ApiResponse::success(
            [
                'student_code' => $studentCode,
                'scope' => $scope,
                'study_year' => $studyYear,
                'semester' => $semester,
                'reset_count' => $resetCount,
            ],
            $resetCount > 0
                ? __('success.student_grade.reset')
                : __('success.student_grade.semester_missing'),
        );
    }
}
