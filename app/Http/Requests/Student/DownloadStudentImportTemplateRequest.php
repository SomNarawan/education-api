<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class DownloadStudentImportTemplateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'curriculum_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'curriculum_id.required' => __('errors.validation.curriculum_required'),
            'curriculum_id.integer' => __('errors.validation.curriculum_invalid'),
            'curriculum_id.min' => __('errors.validation.curriculum_invalid'),
        ];
    }
}
