<?php

namespace App\Http\Requests\Student;

use App\Constants\StudySemester;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResetStudentGradesRequest extends FormRequest
{
    /**
     * Admin-only: enforced by the `role:admin` middleware on the route.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'scope' => ['required', 'string', Rule::in(['all', 'semester', 'course'])],
            'study_year' => [
                'required_if:scope,semester',
                'prohibited_unless:scope,semester',
                'integer',
                'min:1',
            ],
            'semester' => [
                'required_if:scope,semester,course',
                'prohibited_unless:scope,semester,course',
                'integer',
                Rule::in(StudySemester::values()),
            ],
            'course_code' => [
                'required_if:scope,course',
                'prohibited_unless:scope,course',
                'string',
                'max:8',
            ],
            // C.E., as stored with the grade.
            'academic_year' => [
                'required_if:scope,course',
                'prohibited_unless:scope,course',
                'integer',
                'min:1',
            ],
        ];
    }
}
