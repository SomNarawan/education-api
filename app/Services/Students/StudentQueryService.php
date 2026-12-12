<?php

namespace App\Services\Students;

use App\Models\Student;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class StudentQueryService
{
    /**
     * @param  (Closure(Builder): mixed)|null  $scope  limits the rows first, e.g. to what the caller may see
     */
    public function list(array $filters, ?Closure $scope = null): Collection
    {
        $students = $this->listQuery()
            ->when($scope !== null, fn (Builder $query) => $scope($query))
            ->when(
                isset($filters['teacher_id']),
                fn (Builder $query) => $query
                    ->where('teacher_id', $filters['teacher_id'])
                    ->studying()
            )
            ->when(
                isset($filters['department_id']),
                fn (Builder $query) => $query->where('system_department_id', $filters['department_id'])
            )
            ->when(
                isset($filters['study_plan_id']),
                fn (Builder $query) => $query->where('study_plan_id', $filters['study_plan_id'])
            )
            ->when(
                isset($filters['faculty_id']),
                fn (Builder $query) => $query->whereHas(
                    'systemDepartment',
                    fn (Builder $departmentQuery) => $departmentQuery
                        ->where('system_faculty_id', $filters['faculty_id'])
                )
            )
            ->when(
                isset($filters['student_status_id']),
                fn (Builder $query) => $query->where('student_status_id', $filters['student_status_id'])
            )
            ->when(
                isset($filters['search_text']),
                fn (Builder $query) => $this->applyTextSearch($query, trim($filters['search_text']))
            )
            ->when(
                isset($filters['search_note_type_id']) || isset($filters['search_note']),
                fn (Builder $query) => $this->applyNoteSearch(
                    $query,
                    $filters['search_note_type_id'] ?? null,
                    isset($filters['search_note']) ? trim($filters['search_note']) : null,
                )
            )
            ->orderBy('id')
            ->get();

        return $students;
    }

    public function detail(int $id): ?Student
    {
        $student = $this->detailQuery()->find($id);

        return $student;
    }

    private function listQuery(): Builder
    {
        return Student::query()->with([
            'title',
            'studentStatus',
            'systemDepartment.systemFaculty',
        ]);
    }

    private function detailQuery(): Builder
    {
        return Student::query()->with([
            'title',
            'studentStatus',
            'admissionChannel',
            'highSchool.subdistrict.district.province',
            'systemDepartment.systemFaculty',
            'guardianTitle',
            'guardianRelationship',
            'guardianPhoneHistories',
        ]);
    }

    private function applyTextSearch(Builder $query, string $searchText): void
    {
        $query->where(function (Builder $searchQuery) use ($searchText): void {
            $pattern = "%{$searchText}%";

            $searchQuery
                ->where('student_code', 'like', $pattern)
                ->orWhere('first_name_th', 'like', $pattern)
                ->orWhere('last_name_th', 'like', $pattern)
                ->orWhere('student_id_card', 'like', $pattern);
        });
    }

    private function applyNoteSearch(
        Builder $query,
        ?int $noteTypeId,
        ?string $searchNote,
    ): void {
        $query->whereHas('notes', function (Builder $noteQuery) use ($noteTypeId, $searchNote): void {
            $noteQuery
                ->withTrashed()
                ->when(
                    $noteTypeId !== null,
                    fn (Builder $typedNoteQuery) => $typedNoteQuery->where('note_type_id', $noteTypeId)
                )
                ->when($searchNote !== null, function (Builder $searchQuery) use ($searchNote): void {
                    $pattern = "%{$searchNote}%";

                    $searchQuery->where(function (Builder $matchingNoteQuery) use ($pattern): void {
                        $matchingNoteQuery
                            ->where('remark', 'like', $pattern)
                            ->orWhereHas(
                                'noteType',
                                fn (Builder $noteTypeQuery) => $noteTypeQuery->where('note', 'like', $pattern)
                            );
                    });
                });
        });
    }
}
