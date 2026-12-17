<?php

namespace App\Services\Students;

use App\Models\Student;
use App\Models\Title;
use App\Services\Concerns\SearchesByKeyword;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class StudentQueryService
{
    use SearchesByKeyword;

    private const SEARCH_COLUMNS = ['student_code', 'first_name_th', 'last_name_th', 'student_id_card'];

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

    /**
     * Every word must match one of the columns, so "สมชาย ใจดี" finds the
     * student whose first and last names are those words. The list shows names
     * with their title ("น.ส.สมหญิง ใจดี"), so a title in front is accepted too.
     */
    private function applyTextSearch(Builder $query, string $searchText): void
    {
        $searchText = implode(' ', $this->words($searchText));

        $query->where(function (Builder $matches) use ($searchText): void {
            $matches->where(fn (Builder $names) => $this->whereEveryWord($names, $searchText));

            foreach ($this->textsAfterTitle($searchText) as $titleId => $name) {
                $matches->orWhere(function (Builder $titled) use ($titleId, $name): void {
                    $titled->where('title_id', $titleId);
                    $this->whereEveryWord($titled, $name);
                });
            }
        });
    }

    private function whereEveryWord(Builder $query, string $text): void
    {
        foreach ($this->words($text) as $word) {
            $this->whereAnyLike($query, self::SEARCH_COLUMNS, $word);
        }
    }

    /**
     * What follows the title, for each title the text starts with: "นางสาว..."
     * starts with both "นาง" and "นางสาว". A title alone gives nothing: it
     * would list every student who has it.
     *
     * @return array<int, string> by title id
     */
    private function textsAfterTitle(string $searchText): array
    {
        $texts = [];

        foreach (Title::query()->get(['id', 'title_abbr_th', 'title_name_th']) as $title) {
            foreach ([$title->title_abbr_th, $title->title_name_th] as $label) {
                $label = implode(' ', $this->words((string) $label));

                if ($label === '' || ! str_starts_with($searchText, $label)) {
                    continue;
                }

                $name = trim(substr($searchText, strlen($label)));

                if ($name !== '') {
                    $texts[$title->id] = $name;
                }
            }
        }

        return $texts;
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
