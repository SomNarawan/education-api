<?php

namespace App\Http\Controllers\Api;

use App\Actions\Students\SaveStudent;
use App\Actions\Students\UpdateStudentAdvisor;
use App\Auth\StudentAccess;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\ListStudentsRequest;
use App\Http\Requests\Student\ListStudentsWithoutAdvisorRequest;
use App\Http\Requests\Student\ListStudyingStudentsRequest;
use App\Http\Requests\Student\RestoreStudentRequest;
use App\Http\Requests\Student\StudentWriteRequest;
use App\Http\Requests\Student\UpdateStudentAdvisorRequest;
use App\Http\Responses\StudentDetailResponse;
use App\Http\Responses\StudentListResponse;
use App\Http\Responses\StudentWithoutAdvisorResponse;
use App\Models\Student;
use App\Services\Students\StudentQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

class StudentController extends Controller
{
    public function __construct(
        private readonly StudentQueryService $studentQuery,
        private readonly SaveStudent $saveStudent,
        private readonly UpdateStudentAdvisor $updateStudentAdvisor,
        private readonly StudentAccess $access,
    ) {}

    /**
     * API: GET /api/students
     *
     * Only the students the caller may see: a teacher asking for another
     * faculty gets an empty list, a student gets at most themselves.
     */
    public function index(ListStudentsRequest $request): JsonResponse
    {
        $students = $this->studentQuery->list(
            $request->validated(),
            fn (Builder $query) => $this->access->scopeVisible($query),
        );

        return ApiResponse::success(
            StudentListResponse::collection($students)->resolve(),
            __('success.student.list_loaded')
        );
    }

    /**
     * API: GET /api/students/studying?teacher_id={id}&study_plan_id={id}&student_status_id={id}
     *
     * The teacher is applied as a scope, not as the teacher_id filter: that filter
     * also keeps only studying students, and here the status is chosen.
     */
    public function studying(ListStudyingStudentsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $students = $this->studentQuery->list(
            Arr::except($validated, 'teacher_id'),
            fn (Builder $query) => $query->where('teacher_id', $validated['teacher_id']),
        );

        return ApiResponse::success(
            StudentListResponse::collection($students)->resolve(),
            __('success.student.studying_list_loaded')
        );
    }

    /**
     * API: GET /api/students/studying/without-advisor?study_plan_id={id}&student_status_id={id}
     */
    public function studyingWithoutAdvisor(ListStudentsWithoutAdvisorRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $students = Student::query()
            ->with('title')
            ->where('student_status_id', $validated['student_status_id'])
            ->where('study_plan_id', $validated['study_plan_id'])
            ->whereNull('teacher_id')
            ->orderBy('student_code')
            ->get();

        return ApiResponse::success(
            StudentWithoutAdvisorResponse::collection($students)->resolve(),
            __('success.student.without_advisor_loaded')
        );
    }

    /**
     * API: PATCH /api/students/advisor
     */
    public function updateAdvisor(UpdateStudentAdvisorRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->updateStudentAdvisor->execute($request->validated()),
            __('success.student.advisors_updated')
        );
    }

    /**
     * API: GET /api/students/{id}
     */
    public function show(int $id): JsonResponse
    {
        $student = $this->studentQuery->detail($id);

        if ($student === null) {
            return ApiResponse::error(__('errors.student.not_found'), Response::HTTP_NOT_FOUND);
        }

        $this->access->authorizeView($student);

        return ApiResponse::success(
            (new StudentDetailResponse($student))->resolve(),
            __('success.student.loaded')
        );
    }

    /**
     * API: POST /api/students
     */
    public function store(StudentWriteRequest $request): JsonResponse
    {
        $student = $this->saveStudent->create($request->validated());
        $student = $this->studentQuery->detail($student->id);

        return ApiResponse::success(
            (new StudentDetailResponse($student))->resolve(),
            __('success.student.created'),
            Response::HTTP_CREATED
        );
    }

    /**
     * API: PUT|PATCH /api/students/{id}
     */
    public function update(StudentWriteRequest $request, int $id): JsonResponse
    {
        $student = Student::query()->find($id);

        if ($student === null) {
            return ApiResponse::error(__('errors.student.not_found'), Response::HTTP_NOT_FOUND);
        }

        $this->access->authorizeUpdate($student);

        $attributes = $request->validated();
        $updatesGuardianPhone = array_key_exists('guardian_phone', $attributes);
        $updatedBy = $updatesGuardianPhone
            ? $this->actorFromJwt($request)
            : null;

        if ($updatesGuardianPhone && $updatedBy === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $this->saveStudent->update($student, $attributes, $updatedBy);
        $student = $this->studentQuery->detail($student->id);

        return ApiResponse::success(
            (new StudentDetailResponse($student))->resolve(),
            __('success.student.updated')
        );
    }

    /**
     * API: POST /api/students/restore
     *
     * Brings a deleted student back as they were, with their notes and
     * grades. By code: the client has no id for a student it cannot list.
     */
    public function restore(RestoreStudentRequest $request): JsonResponse
    {
        $student = Student::onlyTrashed()
            ->where('student_code', $request->validated('student_code'))
            ->first();

        if ($student === null) {
            return ApiResponse::error(__('errors.student.deleted_not_found'), Response::HTTP_NOT_FOUND);
        }

        $student->restore();

        return ApiResponse::success(
            (new StudentDetailResponse($this->studentQuery->detail($student->id)))->resolve(),
            __('success.student.restored')
        );
    }

    /**
     * API: DELETE /api/students/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        $student = Student::query()->find($id);

        if ($student === null) {
            return ApiResponse::error(__('errors.student.not_found'), Response::HTTP_NOT_FOUND);
        }

        $student->delete();

        return ApiResponse::success(null, __('success.student.deleted'));
    }
}
