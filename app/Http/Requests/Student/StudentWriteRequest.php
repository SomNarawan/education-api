<?php

namespace App\Http\Requests\Student;

use App\Auth\AuthContext;
use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Helpers\ApiResponse;
use App\Models\Student;
use App\Rules\ValidStudyPlan;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class StudentWriteRequest extends FormRequest
{
    /** Tells the client that the code can be brought back with POST /api/students/restore. */
    public const CODE_STUDENT_DELETED = 'STUDENT_DELETED';

    /** All that a student may change on their own profile page. */
    private const STUDENT_EDITABLE_FIELDS = ['phone', 'guardian_phone'];

    /**
     * Only admins write every field. Anyone else who reaches this request is a
     * student updating themselves: other fields are refused, not ignored, so
     * the caller is never told that a change was saved when it was not.
     */
    public function rules(): array
    {
        $rules = $this->fieldRules();

        if (AuthContext::fromRequest($this)->isAdmin()) {
            return $rules;
        }

        foreach (array_diff(array_keys($rules), self::STUDENT_EDITABLE_FIELDS) as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    private function fieldRules(): array
    {
        $studentId = $this->route('id');

        return [
            'student_code' => $this->requiredRules([
                'string',
                'max:10',
                'regex:/^\d+$/',
                Rule::unique('students', 'student_code')
                    ->ignore($studentId),
            ]),
            'student_id_card' => [
                'sometimes',
                'nullable',
                'string',
                'max:13',
                Rule::unique('students', 'student_id_card')
                    ->ignore($studentId),
            ],
            'title_id' => $this->requiredRules(['integer', 'exists:titles,id']),
            'first_name_th' => $this->requiredRules(['string', 'max:50']),
            'last_name_th' => $this->requiredRules(['string', 'max:50']),
            'first_name_en' => ['sometimes', 'nullable', 'string', 'max:50'],
            'last_name_en' => ['sometimes', 'nullable', 'string', 'max:50'],
            'phone' => ['sometimes', 'nullable', 'string', $this->phoneRule()],
            'email' => ['sometimes', 'nullable', 'email', 'max:50'],

            'teacher_id' => [
                'sometimes',
                'nullable',
                'required_with:teacher_full_name',
                'string',
                'max:50',
            ],
            'teacher_full_name' => [
                'sometimes',
                'nullable',
                'required_with:teacher_id',
                'string',
                'max:255',
            ],
            'student_status_id' => $this->requiredRules(['integer', 'exists:student_statuses,id']),
            'student_sub_status_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('student_sub_statuses', 'id')->where(
                    'student_status_id',
                    $this->input('student_status_id')
                        ?? Student::query()->whereKey($studentId)->value('student_status_id'),
                ),
            ],
            'admission_channel_id' => $this->requiredRules(['integer', 'exists:admission_channels,id']),
            'high_school_id' => ['sometimes', 'nullable', 'integer', 'exists:high_schools,id'],
            'curriculum_id' => $this->requiredRules(['integer', 'min:1']),
            'curriculum_code' => $this->requiredRules(['string', 'max:255']),
            'study_plan_id' => $this->requiredRules([
                'integer',
                new ValidStudyPlan(
                    app(CmisApi::class),
                    $this->filled('curriculum_id')
                        ? (int) $this->input('curriculum_id')
                        : null,
                ),
            ]),
            'study_plan_name_th' => $this->requiredRules(['string', 'max:255']),
            'is_international' => $this->requiredRules(['boolean']),
            'system_department_id' => $this->requiredRules([
                'integer',
                Rule::exists('system_departments', 'id')->where('status', Status::ACTIVE),
            ]),
            'entry_year' => $this->requiredRules(['integer', 'between:1901,2155']),
            'guardian_title_id' => ['sometimes', 'nullable', 'integer', 'exists:titles,id'],
            'guardian_first_name_th' => ['sometimes', 'nullable', 'string', 'max:50'],
            'guardian_last_name_th' => ['sometimes', 'nullable', 'string', 'max:50'],
            'guardian_relationship_id' => ['sometimes', 'nullable', 'integer', 'exists:relationships,id'],
            'guardian_phone' => ['sometimes', 'nullable', 'string', $this->phoneRule()],
        ];
    }

    public function messages(): array
    {
        return [
            // Generic rule messages come from lang/th/validation.php, as
            // for every other request.
            'student_code.regex' => 'รหัสนิสิตต้องเป็นตัวเลขเท่านั้น',
            'phone.regex' => $this->phoneMessage(),
            'guardian_phone.regex' => $this->phoneMessage(),
            'student_code.unique' => 'รหัสนิสิตนี้มีอยู่ในระบบแล้ว',
            'student_id_card.unique' => 'เลขประจำตัวประชาชนนี้มีอยู่ในระบบแล้ว',
        ];
    }

    public function attributes(): array
    {
        return [
            'is_international' => 'ประเภทหลักสูตร',
            'student_code' => 'รหัสนิสิต',
            'student_id_card' => 'เลขประจำตัวประชาชน',
            'title_id' => 'คำนำหน้า',
            'first_name_th' => 'ชื่อภาษาไทย',
            'last_name_th' => 'นามสกุลภาษาไทย',
            'first_name_en' => 'ชื่อภาษาอังกฤษ',
            'last_name_en' => 'นามสกุลภาษาอังกฤษ',
            'phone' => 'เบอร์โทรศัพท์',
            'email' => 'อีเมล',
            'teacher_id' => 'รหัสอาจารย์ที่ปรึกษา',
            'teacher_full_name' => 'ชื่ออาจารย์ที่ปรึกษา',
            'student_status_id' => 'สถานภาพนิสิต',
            'student_sub_status_id' => 'สถานะย่อย',
            'admission_channel_id' => 'ช่องทางการรับเข้า',
            'high_school_id' => 'โรงเรียนเดิม',
            'curriculum_id' => 'หลักสูตร',
            'curriculum_code' => 'รหัสหลักสูตร',
            'study_plan_id' => 'แผนการเรียน',
            'study_plan_name_th' => 'ชื่อแผนการเรียน',
            'system_department_id' => 'ภาควิชา',
            'entry_year' => 'ปีที่เข้าศึกษา',
            'guardian_title_id' => 'คำนำหน้าผู้ปกครอง',
            'guardian_first_name_th' => 'ชื่อผู้ปกครอง',
            'guardian_last_name_th' => 'นามสกุลผู้ปกครอง',
            'guardian_relationship_id' => 'ความสัมพันธ์ผู้ปกครอง',
            'guardian_phone' => 'เบอร์โทรศัพท์ผู้ปกครอง',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors()->toArray();
        $code = null;

        // A deleted student keeps their code and ID card but is in no list,
        // so "already in the system" alone would leave the admin stuck. Only
        // admins get here: for a student these fields fail before "unique".
        foreach (['student_code', 'student_id_card'] as $field) {
            $deleted = isset($validator->failed()[$field]['Unique'])
                ? Student::onlyTrashed()->where($field, $this->input($field))->first()
                : null;

            if ($deleted === null) {
                continue;
            }

            $errors[$field] = [__("errors.student.{$field}_deleted", [
                'code' => $deleted->student_code,
                'name' => "{$deleted->first_name_th} {$deleted->last_name_th}",
            ])];

            // Only adding can turn into a restore.
            if ($field === 'student_code' && $this->isMethod('post')) {
                $code = self::CODE_STUDENT_DELETED;
            }
        }

        throw new HttpResponseException(
            ApiResponse::error(
                __('errors.student.invalid_data'),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                $errors,
                $code,
            ),
        );
    }

    /**
     * Students may save a 9-digit landline on their own profile page, so an
     * update accepts one; a new student needs a 10-digit number.
     */
    private function phoneRule(): string
    {
        return $this->isMethod('post') ? 'regex:/^0\d{9}$/' : 'regex:/^0\d{8,9}$/';
    }

    private function phoneMessage(): string
    {
        return __('errors.validation.phone_format', ['digits' => $this->isMethod('post') ? '10' : '9-10']);
    }

    private function requiredRules(array $rules): array
    {
        return [$this->isMethod('post') ? 'required' : 'sometimes', ...$rules];
    }
}
