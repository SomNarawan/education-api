<?php

namespace App\Auth;

use App\Helpers\ApiResponse;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which students the caller may see and change, by the role they act as.
 *
 * - admin: every student.
 * - teacher: the students the web app lists for them, i.e. their advisees,
 *   their department and their faculty (the faculty already covers the other
 *   two; they are kept for teachers whose token has no faculty_id).
 * - student: only themselves.
 *
 * Only admins and the student themselves may change a student's record.
 */
class StudentAccess
{
    /**
     * Read per call: controllers holding this class are built before
     * AuthenticateJwt has run.
     */
    private function auth(): AuthContext
    {
        return app(AuthContext::class);
    }

    public function canView(Student $student): bool
    {
        if ($this->auth()->isAdmin()) {
            return true;
        }

        if ($this->auth()->isStudent()) {
            return $this->isSelf($student);
        }

        if (! $this->auth()->isTeacher()) {
            return false;
        }

        if ($this->auth()->nontriId !== null && $student->teacher_id === $this->auth()->nontriId) {
            return true;
        }

        if ($this->auth()->departmentId !== null && (int) $student->system_department_id === $this->auth()->departmentId) {
            return true;
        }

        return $this->auth()->facultyId !== null
            && $this->facultyDepartments($this->auth()->facultyId)
                ->where('id', $student->system_department_id)
                ->exists();
    }

    public function canUpdate(Student $student): bool
    {
        return $this->auth()->isAdmin() || ($this->auth()->isStudent() && $this->isSelf($student));
    }

    /**
     * Limits a student query to the rows canView() allows.
     */
    public function scopeVisible(Builder $query): Builder
    {
        if ($this->auth()->isAdmin()) {
            return $query;
        }

        if ($this->auth()->isStudent() && $this->auth()->studentCode() !== null) {
            return $query->where('student_code', $this->auth()->studentCode());
        }

        if (! $this->auth()->isTeacher()) {
            return $query->whereRaw('1 = 0');
        }

        $teacherId = $this->auth()->nontriId;
        $departmentId = $this->auth()->departmentId;
        $facultyId = $this->auth()->facultyId;

        if ($teacherId === null && $departmentId === null && $facultyId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($teacherId, $departmentId, $facultyId): void {
            $visible
                ->when($teacherId !== null, fn (Builder $q) => $q->orWhere('teacher_id', $teacherId))
                ->when($departmentId !== null, fn (Builder $q) => $q->orWhere('system_department_id', $departmentId))
                ->when($facultyId !== null, fn (Builder $q) => $q->orWhereIn(
                    'system_department_id',
                    $this->facultyDepartments($facultyId)->select('id')
                ));
        });
    }

    public function authorizeView(Student $student): void
    {
        if (! $this->canView($student)) {
            $this->deny();
        }
    }

    public function authorizeUpdate(Student $student): void
    {
        if (! $this->canUpdate($student)) {
            $this->deny();
        }
    }

    /**
     * For routes keyed by student code. An admin may read data for a code with
     * no student row (imported files can exist first); anyone else needs the
     * row to check access against.
     */
    public function authorizeViewByCode(string $studentCode): void
    {
        if ($this->auth()->isAdmin()) {
            return;
        }

        if ($this->auth()->isStudent()) {
            if ($this->auth()->studentCode() !== $studentCode) {
                $this->deny();
            }

            return;
        }

        $student = Student::query()->where('student_code', $studentCode)->first();

        if ($student === null || ! $this->canView($student)) {
            $this->deny();
        }
    }

    /**
     * Read straight from the table: SystemDepartment hides inactive
     * departments, and a department being closed must not hide its students
     * from the faculty's teachers.
     */
    private function facultyDepartments(int $facultyId): QueryBuilder
    {
        return DB::table('system_departments')->where('system_faculty_id', $facultyId);
    }

    private function isSelf(Student $student): bool
    {
        return $this->auth()->studentCode() !== null && $student->student_code === $this->auth()->studentCode();
    }

    private function deny(): never
    {
        throw new HttpResponseException(ApiResponse::error(
            __('errors.student.forbidden'),
            Response::HTTP_FORBIDDEN
        ));
    }
}
