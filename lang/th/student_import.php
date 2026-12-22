<?php

// Messages about the cells of a student import file. They name a column the
// way the file does, so the wording differs from validation.php.
return [
    'rules' => [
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
    ],

    'attributes' => [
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
    ],

    // Columns filled with a name that is looked up in the master data.
    'references' => [
        'title_id' => 'คำนำหน้า',
        'admission_channel_id' => 'ช่องทางรับเข้า',
        'high_school_id' => 'โรงเรียน ม.ปลาย',
        'guardian_title_id' => 'คำนำหน้าผู้ปกครอง',
        'guardian_relationship_id' => 'ความสัมพันธ์',
        'student_status_id' => 'สถานะปัจจุบัน',
    ],

    'reference_required' => ':label จำเป็นต้องระบุ',
    'advisor_not_found' => 'ไม่พบอาจารย์ที่ปรึกษา ":value" ในหลักสูตรที่เลือก',
    'advisor_ambiguous' => 'พบอาจารย์ที่ปรึกษาชื่อ ":value" มากกว่าหนึ่งคน กรุณาระบุรหัสบัญชีผู้ใช้ในไฟล์แทนชื่อ',
];
