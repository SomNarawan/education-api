<?php

namespace App\Http\Requests\AdvisorSummary;

use Illuminate\Foundation\Http\FormRequest;

class ShowAdvisorSummaryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'teacher_id' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
