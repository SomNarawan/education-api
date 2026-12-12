<?php

namespace App\Http\Requests\Curriculum;

use Illuminate\Foundation\Http\FormRequest;

class ListCurriculumCategoriesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'study_plan_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
