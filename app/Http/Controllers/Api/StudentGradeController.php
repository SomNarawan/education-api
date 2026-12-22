<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\StudyPlanUnavailableException;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\ResetStudentGradesRequest;
use App\Models\Student;
use App\Services\Grades\StudentGradeAttemptList;
use App\Services\Grades\StudentGradeJsonGenerator;
use App\Services\Grades\StudentGradePlanResolver;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class StudentGradeController extends Controller
{
    public function __construct(
        private readonly StudentGradePlanResolver $planResolver,
        private readonly StudentGradeJsonGenerator $generator,
        private readonly StudentGradeAttemptList $attemptList,
    ) {}

    /**
     * API: GET /api/students/{id}/grades
     */
    public function index(int $id): JsonResponse
    {
        if (! Student::query()->whereKey($id)->exists()) {
            return ApiResponse::error(
                __('errors.student.not_found'),
                Response::HTTP_NOT_FOUND,
            );
        }

        return ApiResponse::success(
            $this->attemptList->get($id),
            __('success.student_grade.loaded'),
        );
    }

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

        $validated = $request->validated();
        $scope = $validated['scope'];

        if ($scope === 'all') {
            $resetCount = $this->generator->resetAll($id);

            return $this->resetResponse(
                $student->student_code,
                $scope,
                $resetCount,
            );
        }

        try {
            return $scope === 'course'
                ? $this->resetCourse($student, $id, $validated)
                : $this->resetSemester($student, $id, $validated);
        } catch (StudyPlanUnavailableException $exception) {
            // Thrown before anything is removed.
            return ApiResponse::error($exception->getMessage(), Response::HTTP_CONFLICT);
        }
    }

    private function resetSemester(Student $student, int $id, array $validated): JsonResponse
    {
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
            $id,
            $studyYear,
            $semester,
            $resolvedPlan['courses'],
            $resolvedPlan['study_plan_id'],
        );

        return $this->resetResponse(
            $student->student_code,
            'semester',
            $resetCount,
            ['study_year' => $studyYear, 'semester' => $semester],
        );
    }

    /**
     * Any term can be chosen, the current one included: the grade is named
     * exactly, and a wrong import may well be of this term.
     */
    private function resetCourse(Student $student, int $id, array $validated): JsonResponse
    {
        $semester = (int) $validated['semester'];
        $academicYear = (int) $validated['academic_year'];
        $resolvedPlan = $this->planResolver->resolve(
            $student,
            (int) $student->curriculum_id,
        );
        $resetCount = $this->generator->resetCourse(
            $id,
            $validated['course_code'],
            $academicYear,
            $semester,
            $resolvedPlan['courses'],
            $resolvedPlan['study_plan_id'],
        );

        return $this->resetResponse(
            $student->student_code,
            'course',
            $resetCount,
            [
                'semester' => $semester,
                'course_code' => $validated['course_code'],
                'academic_year' => $academicYear,
            ],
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

    /**
     * @param  array<string, int|string>  $target  what the scope was narrowed to
     */
    private function resetResponse(
        string $studentCode,
        string $scope,
        ?int $resetCount,
        array $target = [],
    ): JsonResponse {
        if ($resetCount === null) {
            return ApiResponse::error(
                __('errors.student.grade_data_not_found'),
                Response::HTTP_NOT_FOUND,
            );
        }

        $missingMessage = $scope === 'course'
            ? 'success.student_grade.course_missing'
            : 'success.student_grade.semester_missing';

        return ApiResponse::success(
            [
                'student_code' => $studentCode,
                'scope' => $scope,
                'study_year' => $target['study_year'] ?? null,
                'semester' => $target['semester'] ?? null,
                'course_code' => $target['course_code'] ?? null,
                'academic_year' => $target['academic_year'] ?? null,
                'reset_count' => $resetCount,
            ],
            __($resetCount > 0 ? 'success.student_grade.reset' : $missingMessage),
        );
    }
}
