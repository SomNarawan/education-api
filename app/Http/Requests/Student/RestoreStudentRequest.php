<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

class RestoreStudentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'student_code' => ['required', 'string', 'max:10'],
        ];
    }

    public function attributes(): array
    {
        return ['student_code' => 'รหัสนิสิต'];
    }
}
