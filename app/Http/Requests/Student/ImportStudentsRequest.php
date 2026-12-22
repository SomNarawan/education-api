<?php

namespace App\Http\Requests\Student;

use App\Constants\Status;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The drop-down choices arrive as ids only. The department is checked here;
 * the curriculum and plan are checked against CMIS by StudentImportSelection,
 * which also supplies the values saved on each student.
 */
class ImportStudentsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx', 'max:20480'],
            'system_department_id' => [
                'required',
                'integer',
                Rule::exists('system_departments', 'id')->where('status', Status::ACTIVE),
            ],
            'curriculum_id' => ['required', 'integer', 'min:1'],
            'study_plan_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => __('errors.import.student_file_required'),
            'file.file' => __('errors.import.file_invalid'),
            'file.mimes' => __('errors.import.file_not_xlsx'),
            'file.max' => __('errors.import.file_too_large'),
            'system_department_id.required' => __('errors.validation.department_required'),
            'system_department_id.integer' => __('errors.validation.department_invalid'),
            'system_department_id.exists' => __('errors.validation.department_inactive'),
            'curriculum_id.required' => __('errors.validation.curriculum_required'),
            'curriculum_id.integer' => __('errors.validation.curriculum_invalid'),
            'curriculum_id.min' => __('errors.validation.curriculum_invalid'),
            'study_plan_id.required' => __('errors.validation.import_study_plan_required'),
            'study_plan_id.integer' => __('errors.validation.import_study_plan_invalid'),
            'study_plan_id.min' => __('errors.validation.import_study_plan_invalid'),
        ];
    }
}
