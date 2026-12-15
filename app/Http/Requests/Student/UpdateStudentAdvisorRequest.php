<?php

namespace App\Http\Requests\Student;

use App\Enums\ListOfValueType;
use App\Rules\ValidStudyPlan;
use App\Services\ListOfValues\ListOfValueService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStudentAdvisorRequest extends FormRequest
{
    private ?ValidStudyPlan $studyPlanRule = null;

    public function rules(): array
    {
        return [
            'study_plan_id' => [
                'required',
                'integer',
                $this->studyPlanRule = app(ValidStudyPlan::class),
            ],
            'teacher_id' => [
                'required',
                'string',
                'max:50',
            ],
            'teacher_full_name' => ['required', 'string', 'max:255'],
            'assign_student_ids' => ['present', 'array'],
            'assign_student_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('students', 'id')->whereNull('deleted_at'),
            ],
            'remove_student_ids' => ['present', 'array'],
            'remove_student_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('students', 'id')->whereNull('deleted_at'),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $assignIds = $this->input('assign_student_ids', []);
                $removeIds = $this->input('remove_student_ids', []);

                if (! is_array($assignIds) || ! is_array($removeIds)) {
                    return;
                }

                if ($assignIds === [] && $removeIds === []) {
                    $validator->errors()->add(
                        'student_ids',
                        __('errors.validation.advisor_change_required')
                    );
                }

                if (array_intersect($assignIds, $removeIds) !== []) {
                    $validator->errors()->add(
                        'student_ids',
                        __('errors.validation.advisor_action_conflict')
                    );
                }

                // Only a new assignment needs a current instructor: students of
                // one who left the curriculum can still be taken off them.
                if ($assignIds !== []) {
                    $this->validateAdvisorBelongsToCurriculum($validator);
                }
            },
        ];
    }

    /**
     * The advisor must be one of the instructors CMIS lists for the
     * curriculum of the chosen study plan, as the screen offers.
     */
    private function validateAdvisorBelongsToCurriculum(Validator $validator): void
    {
        $curriculumId = $this->studyPlanRule?->curriculumId();
        $teacherId = $this->input('teacher_id');

        if ($curriculumId === null || ! is_string($teacherId)
            || $validator->errors()->hasAny(['study_plan_id', 'teacher_id'])) {
            return;
        }

        $personnelIds = app(ListOfValueService::class)
            ->get(ListOfValueType::CurriculumPersonnel, ['curriculum_id' => $curriculumId])
            ->pluck('id')
            ->all();

        if (! in_array(trim($teacherId), $personnelIds, true)) {
            $validator->errors()->add('teacher_id', __('errors.validation.advisor_not_in_curriculum'));
        }
    }
}
