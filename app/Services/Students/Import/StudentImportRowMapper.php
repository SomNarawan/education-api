<?php

namespace App\Services\Students\Import;

use App\Constants\Status;
use App\Models\Student;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Turns one import row into student attributes and validates them.
 */
class StudentImportRowMapper
{
    public function __construct(private readonly StudentImportReferences $references) {}

    /**
     * $context holds the values chosen on the import form, the same for every
     * row: system_department_id, curriculum_id, curriculum_code,
     * study_plan_id, study_plan_name_th and is_international.
     *
     * @param  list<string>  $row  one value per StudentImportLayout::HEADERS column
     * @param  array<string, array>  $lookups  from StudentImportReferences::load()
     * @param  array<string, mixed>  $context
     * @return array{0: array<string, mixed>, 1: array<string, string>} attributes, and a message per attribute whose name did not resolve
     */
    public function attributes(array $row, array $lookups, array $context): array
    {
        $errors = [];
        $titleId = $this->references->resolveId($row[2], $lookups['titles'], 'คำนำหน้า', true, $errors, 'title_id');
        $admissionChannelId = $this->references->resolveId($row[11], $lookups['admission_channels'], 'ช่องทางรับเข้า', true, $errors, 'admission_channel_id');
        $highSchoolId = $this->references->resolveId($row[12], $lookups['high_schools'], 'โรงเรียน ม.ปลาย', false, $errors, 'high_school_id');
        $guardianTitleId = $this->references->resolveId($row[13], $lookups['titles'], 'คำนำหน้าผู้ปกครอง', false, $errors, 'guardian_title_id');
        $relationshipId = $this->references->resolveId($row[16], $lookups['relationships'], 'ความสัมพันธ์', false, $errors, 'guardian_relationship_id');
        $studentStatusId = $this->references->resolveId($row[18], $lookups['student_statuses'], 'สถานะปัจจุบัน', true, $errors, 'student_status_id');
        [$teacherId, $teacherFullName] = $this->references->resolveAdvisor($row[10], $lookups['advisors'], $errors, 'teacher_id');

        return [[
            'student_code' => $row[0] === '' ? null : $row[0],
            'student_id_card' => $this->optional($row[1]),
            'title_id' => $titleId,
            'first_name_th' => $row[3],
            'last_name_th' => $row[4],
            'first_name_en' => $this->optional($row[5]),
            'last_name_en' => $this->optional($row[6]),
            'phone' => $this->phone($row[7]),
            'email' => $this->optional($row[8]),
            'system_department_id' => $context['system_department_id'],
            'curriculum_id' => $context['curriculum_id'],
            'curriculum_code' => $context['curriculum_code'],
            'study_plan_id' => $context['study_plan_id'],
            'study_plan_name_th' => $context['study_plan_name_th'],
            'entry_year' => $this->entryYear($row[9]),
            'teacher_id' => $teacherId,
            'teacher_full_name' => $teacherFullName,
            'admission_channel_id' => $admissionChannelId,
            'high_school_id' => $highSchoolId,
            'guardian_title_id' => $guardianTitleId,
            'guardian_first_name_th' => $this->optional($row[14]),
            'guardian_last_name_th' => $this->optional($row[15]),
            'guardian_relationship_id' => $relationshipId,
            'guardian_phone' => $this->phone($row[17]),
            'student_status_id' => $studentStatusId,
            'is_international' => $context['is_international'],
        ], $errors];
    }

    /**
     * @param  Student|null  $student  the existing student the row updates
     */
    public function validator(array $attributes, ?Student $student): Validator
    {
        return ValidatorFactory::make(
            $attributes,
            $this->rules($student),
            $this->messages(),
            $this->attributeNames(),
        );
    }

    private function rules(?Student $student): array
    {
        $studentCodeUnique = Rule::unique('students', 'student_code');
        $studentIdCardUnique = Rule::unique('students', 'student_id_card');

        if ($student !== null) {
            $studentCodeUnique->ignore($student->getKey());
            $studentIdCardUnique->ignore($student->getKey());
        }

        return [
            'student_code' => [
                'bail',
                'required',
                'string',
                'max:10',
                'regex:/^\d+$/',
                $studentCodeUnique,
            ],
            'student_id_card' => ['nullable', 'string', 'max:13', $studentIdCardUnique],
            'title_id' => ['required', 'integer', Rule::exists('titles', 'id')],
            'first_name_th' => ['required', 'string', 'max:50'],
            'last_name_th' => ['required', 'string', 'max:50'],
            'first_name_en' => ['nullable', 'string', 'max:50'],
            'last_name_en' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'digits:10'],
            'email' => ['nullable', 'email', 'max:50'],
            'system_department_id' => [
                'required',
                'integer',
                Rule::exists('system_departments', 'id')->where('status', Status::ACTIVE),
            ],
            'curriculum_id' => ['required', 'integer', 'min:1'],
            'curriculum_code' => ['required', 'string', 'max:255'],
            'study_plan_id' => ['required', 'integer', 'min:1'],
            'study_plan_name_th' => ['required', 'string', 'max:255'],
            'entry_year' => ['bail', 'required', 'integer', 'between:1901,2155'],
            'teacher_id' => ['nullable', 'string', 'max:50'],
            'teacher_full_name' => ['nullable', 'string', 'max:255'],
            'admission_channel_id' => ['required', 'integer', Rule::exists('admission_channels', 'id')],
            'high_school_id' => ['nullable', 'integer', Rule::exists('high_schools', 'id')],
            'guardian_title_id' => ['nullable', 'integer', Rule::exists('titles', 'id')],
            'guardian_first_name_th' => ['nullable', 'string', 'max:50'],
            'guardian_last_name_th' => ['nullable', 'string', 'max:50'],
            'guardian_relationship_id' => ['nullable', 'integer', Rule::exists('relationships', 'id')],
            'guardian_phone' => ['nullable', 'string', 'digits:10'],
            'student_status_id' => ['required', 'integer', Rule::exists('student_statuses', 'id')],
            'is_international' => ['required', 'boolean'],
        ];
    }

    private function messages(): array
    {
        return [
            'required' => ':attribute จำเป็นต้องระบุ',
            'string' => ':attribute ต้องเป็นข้อความ',
            'digits' => ':attribute ต้องเป็นตัวเลข :digits หลัก',
            'integer' => ':attribute ต้องเป็นจำนวนเต็ม',
            'numeric' => ':attribute ต้องเป็นตัวเลข',
            'email' => ':attribute รูปแบบไม่ถูกต้อง',
            'max' => ':attribute ต้องยาวไม่เกิน :max ตัวอักษร',
            'between' => ':attribute ต้องอยู่ระหว่าง :min ถึง :max',
            'min' => ':attribute ต้องไม่น้อยกว่า :min',
            'in' => ':attribute ไม่อยู่ในตัวเลือกที่กำหนด',
            'unique' => ':attribute มีอยู่ในระบบแล้ว',
        ];
    }

    private function attributeNames(): array
    {
        return [
            'student_code' => 'รหัสนิสิต',
            'student_id_card' => 'เลขบัตรประชาชน',
            'first_name_th' => 'ชื่อภาษาไทย',
            'last_name_th' => 'นามสกุลภาษาไทย',
            'first_name_en' => 'ชื่อภาษาอังกฤษ',
            'last_name_en' => 'นามสกุลภาษาอังกฤษ',
            'phone' => 'เบอร์โทร',
            'email' => 'อีเมล',
            'system_department_id' => 'ภาควิชา',
            'entry_year' => 'ปีเข้าเรียน',
            'teacher_id' => 'อาจารย์ที่ปรึกษา',
            'teacher_full_name' => 'อาจารย์ที่ปรึกษา',
            'guardian_first_name_th' => 'ชื่อผู้ปกครอง',
            'guardian_last_name_th' => 'นามสกุลผู้ปกครอง',
            'guardian_phone' => 'เบอร์โทรผู้ปกครอง',
        ];
    }

    private function optional(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * Excel drops the leading zero when a phone number is typed into a number
     * cell (0812345678 becomes 812345678), so nine digits get it back.
     */
    private function phone(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return preg_match('/^[1-9]\d{8}$/', $value) === 1 ? "0{$value}" : $value;
    }

    /**
     * A four-digit Buddhist year becomes A.D.; anything else is left for
     * validation to reject.
     */
    private function entryYear(string $value): mixed
    {
        if ($value === '' || ! preg_match('/^\d{4}$/', $value)) {
            return $value;
        }

        $year = (int) $value;

        return $year >= 2400 ? $year - 543 : $year;
    }
}
