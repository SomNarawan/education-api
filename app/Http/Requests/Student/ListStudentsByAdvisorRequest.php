<?php

namespace App\Http\Requests\Student;

use App\Rules\ValidStudyPlan;
use Illuminate\Foundation\Http\FormRequest;

class ListStudentsByAdvisorRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'teacher_id' => ['required', 'string', 'max:50'],
            'study_plan_id' => [
                'required',
                'integer',
                app(ValidStudyPlan::class),
            ],
            'student_status_id' => ['required', 'integer', 'exists:student_statuses,id'],
        ];
    }
}
