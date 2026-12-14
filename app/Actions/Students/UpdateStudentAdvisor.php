<?php

namespace App\Actions\Students;

use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateStudentAdvisor
{
    public function execute(array $attributes): array
    {
        return DB::transaction(function () use ($attributes): array {
            $studyPlanId = (int) $attributes['study_plan_id'];
            $teacherId = $attributes['teacher_id'];
            $assignIds = $attributes['assign_student_ids'];
            $removeIds = $attributes['remove_student_ids'];
            $requestedIds = array_values(array_unique([
                ...$assignIds,
                ...$removeIds,
            ]));
            $students = Student::query()
                ->whereIn('id', $requestedIds)
                ->lockForUpdate()
                ->get(['id', 'student_code', 'teacher_id', 'teacher_full_name', 'study_plan_id'])
                ->keyBy('id');

            $invalidStudyPlanIds = collect($requestedIds)
                ->filter(
                    fn (int $studentId): bool => (int) $students->get($studentId)?->study_plan_id !== $studyPlanId
                )
                ->values()
                ->all();

            if ($invalidStudyPlanIds !== []) {
                throw ValidationException::withMessages([
                    'student_ids' => __('errors.validation.advisor_wrong_study_plan', [
                        'students' => $this->describe($students, $invalidStudyPlanIds),
                    ]),
                ]);
            }

            // Another admin gave the student an advisor after this screen loaded.
            $conflictingIds = $this->idsAdvisedByAnother($students, $assignIds, $teacherId);

            if ($conflictingIds !== []) {
                throw ValidationException::withMessages([
                    'assign_student_ids' => __('errors.validation.advisor_already_assigned', [
                        'students' => $this->describe($students, $conflictingIds, withAdvisor: true),
                    ]),
                ]);
            }

            // Another admin moved the student to someone else meanwhile: removing
            // would change nothing, so say so instead of reporting 0 removed.
            $movedIds = $this->idsAdvisedByAnother($students, $removeIds, $teacherId);

            if ($movedIds !== []) {
                throw ValidationException::withMessages([
                    'remove_student_ids' => __('errors.validation.advisor_not_assigned', [
                        'students' => $this->describe($students, $movedIds, withAdvisor: true),
                    ]),
                ]);
            }

            $assignedCount = $assignIds === []
                ? 0
                : Student::query()
                    ->whereIn('id', $assignIds)
                    ->where('study_plan_id', $studyPlanId)
                    ->update([
                        'teacher_id' => $teacherId,
                        'teacher_full_name' => $attributes['teacher_full_name'],
                    ]);

            $removedCount = $removeIds === []
                ? 0
                : Student::query()
                    ->whereIn('id', $removeIds)
                    ->where('study_plan_id', $studyPlanId)
                    ->where('teacher_id', $teacherId)
                    ->update(['teacher_id' => null, 'teacher_full_name' => null]);

            return [
                'study_plan_id' => $studyPlanId,
                'teacher_id' => $teacherId,
                'assign_student_ids' => $assignIds,
                'remove_student_ids' => $removeIds,
                'assigned_count' => $assignedCount,
                'removed_count' => $removedCount,
            ];
        });
    }

    /**
     * @param  list<int>  $studentIds
     * @return list<int>
     */
    private function idsAdvisedByAnother(Collection $students, array $studentIds, string $teacherId): array
    {
        return collect($studentIds)
            ->filter(function (int $studentId) use ($students, $teacherId): bool {
                $advisorId = $students->get($studentId)?->teacher_id;

                return $advisorId !== null && $advisorId !== $teacherId;
            })
            ->values()
            ->all();
    }

    /**
     * Student codes staff can recognise, with the current advisor when asked.
     *
     * @param  list<int>  $studentIds
     */
    private function describe(Collection $students, array $studentIds, bool $withAdvisor = false): string
    {
        return collect($studentIds)
            ->map(function (int $studentId) use ($students, $withAdvisor): string {
                $student = $students->get($studentId);
                $code = trim((string) $student?->student_code) ?: (string) $studentId;
                $advisor = trim((string) ($student?->teacher_full_name ?: $student?->teacher_id));

                return $withAdvisor && $advisor !== '' ? "{$code} ({$advisor})" : $code;
            })
            ->implode(', ');
    }
}
