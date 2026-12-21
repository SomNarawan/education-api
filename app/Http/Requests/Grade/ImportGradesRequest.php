<?php

namespace App\Http\Requests\Grade;

use Illuminate\Foundation\Http\FormRequest;

class ImportGradesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:xlsx', 'max:20480'],
            'curriculum_id' => ['required', 'integer', 'min:1'],
            'curriculum_name' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => __('errors.import.grade_file_required'),
            'file.file' => __('errors.import.file_invalid'),
            'file.extensions' => __('errors.import.file_not_xlsx'),
            'file.max' => __('errors.import.file_too_large'),
            'curriculum_id.required' => __('errors.validation.curriculum_required'),
            'curriculum_id.integer' => __('errors.validation.curriculum_invalid'),
            'curriculum_id.min' => __('errors.validation.curriculum_invalid'),
            'curriculum_name.required' => __('errors.validation.curriculum_name_required'),
        ];
    }
}
