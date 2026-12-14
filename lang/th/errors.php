<?php

return [
    'internal_server' => 'เกิดข้อผิดพลาดภายในระบบ',
    'validation_failed' => 'ข้อมูลที่ส่งมาไม่ถูกต้อง',

    // Messages for HTTP errors the framework raises with English text.
    'http' => [
        400 => 'คำขอไม่ถูกต้อง',
        401 => 'กรุณาเข้าสู่ระบบ',
        403 => 'ไม่มีสิทธิ์ใช้งานส่วนนี้',
        404 => 'ไม่พบข้อมูลหรือหน้าที่ต้องการ',
        405 => 'ไม่รองรับวิธีการเรียกใช้งานนี้',
        413 => 'ข้อมูลหรือไฟล์ที่ส่งมามีขนาดใหญ่เกินไป',
        419 => 'เซสชันหมดอายุ กรุณาลองใหม่อีกครั้ง',
        429 => 'มีการเรียกใช้งานถี่เกินไป กรุณารอสักครู่แล้วลองใหม่',
        503 => 'ระบบปิดปรับปรุงชั่วคราว กรุณาลองใหม่ภายหลัง',
    ],

    'common' => [
        'actor_missing' => 'ไม่พบข้อมูลผู้ดำเนินการในโทเคน',
    ],

    'auth' => [
        'missing_bearer_token' => 'ไม่พบโทเคนสำหรับเข้าสู่ระบบ',
        'invalid_token' => 'โทเคนสำหรับเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุ',
        'not_configured' => 'ระบบยืนยันตัวตนยังไม่ได้รับการตั้งค่า',
        'portal_session_ended' => 'เซสชันจากพอร์ทัลสิ้นสุดแล้ว กรุณาเข้าสู่ระบบจากพอร์ทัลอีกครั้ง',
        'portal_session_required' => 'โทเคนไม่ได้เชื่อมโยงกับเซสชันจากพอร์ทัล',
        'student_endpoint_forbidden' => 'นิสิตไม่มีสิทธิ์เรียกใช้งานส่วนนี้',
        'nontri_id_missing' => 'ไม่พบรหัสบัญชีนนทรีในโทเคน',
        'teacher_admin_only' => 'ส่วนนี้สำหรับอาจารย์และผู้ดูแลระบบเท่านั้น',
        'admin_only' => 'เฉพาะผู้ดูแลระบบเท่านั้นที่ใช้งานส่วนนี้ได้',
        'role_forbidden' => 'บทบาทนี้ไม่มีสิทธิ์ใช้งานส่วนนี้',
        'portal_token_invalid' => 'โทเคนจากพอร์ทัลไม่ถูกต้องหรือหมดอายุ กรุณาเข้าสู่ระบบจากพอร์ทัลอีกครั้ง',
        'portal_role_forbidden' => 'บัญชีนี้ไม่มีสิทธิ์ใช้งานระบบในบทบาทที่เลือก',
        'portal_token_used' => 'โทเคนจากพอร์ทัลหมดอายุหรือถูกใช้ไปแล้ว กรุณาเข้าสู่ระบบจากพอร์ทัลอีกครั้ง',
        'portal_unavailable' => 'ระบบกลางไม่ตอบสนอง กรุณาลองใหม่อีกครั้งภายหลัง',
    ],

    'master_data' => [
        'not_found' => [
            'title_name_th' => 'ไม่พบข้อมูลคำนำหน้าชื่อ',
            'channel_name' => 'ไม่พบข้อมูลช่องทางการรับเข้า',
            'relationship_name' => 'ไม่พบข้อมูลความสัมพันธ์',
            'status_name' => 'ไม่พบข้อมูลสถานะนิสิต',
            'note' => 'ไม่พบข้อมูลประเภทบันทึก',
        ],
    ],

    'student' => [
        'not_found' => 'ไม่พบข้อมูลนิสิต',
        'forbidden' => 'ไม่มีสิทธิ์เข้าถึงข้อมูลของนิสิตคนนี้',
        'invalid_data' => 'ข้อมูลนิสิตไม่ถูกต้อง',
        'academic_overview_invalid' => 'ข้อมูลภาพรวมการศึกษาไม่ถูกต้อง',
        'unattempted_courses_invalid' => 'ข้อมูลรายวิชาที่ยังไม่ได้ลงทะเบียนไม่ถูกต้อง',
        'enrollment_invalid' => 'ข้อมูลการลงทะเบียนไม่ถูกต้อง',
        'enrollment_not_found' => 'ไม่พบข้อมูลการลงทะเบียน',
        'enrollment_status_not_found' => 'ไม่พบข้อมูลสถานะการลงทะเบียน',
        'graph_not_found' => 'ไม่พบข้อมูลกราฟ',
        'json_invalid' => 'ข้อมูล JSON ไม่ถูกต้อง',
        'grade_data_not_found' => 'ไม่พบข้อมูลผลการเรียนของนิสิต',
        'previous_semester_only' => 'สามารถล้างผลการเรียนได้เฉพาะภาคการศึกษาก่อนหน้าภาคการศึกษาปัจจุบันเท่านั้น',
        'previous_semester_required' => 'ชั้นปีและภาคการศึกษาที่เลือกต้องอยู่ก่อนภาคการศึกษาปัจจุบัน',
    ],

    'validation' => [
        'study_plan_invalid' => ':attribute ที่เลือกไม่ถูกต้อง',
        'search_criteria_required' => 'กรุณาระบุรหัสบัญชีนนทรี ชื่อ-นามสกุล หรือหน่วยงานอย่างน้อยหนึ่งรายการ',
        'note_detail_required' => 'กรุณากรอกรายละเอียด',
        'search_note_detail_required' => 'กรุณากรอกรายละเอียดบันทึก',
        'advisor_change_required' => 'กรุณาเลือกนิสิตที่จะเพิ่มหรือนำอาจารย์ที่ปรึกษาออกอย่างน้อยหนึ่งคน',
        'advisor_action_conflict' => 'ไม่สามารถเพิ่มและนำอาจารย์ที่ปรึกษาออกจากนิสิตคนเดียวกันพร้อมกันได้',
        'advisor_wrong_study_plan' => 'นิสิตไม่ได้อยู่ในแผนการเรียนที่เลือก: :students',
        'advisor_already_assigned' => 'นิสิตมีอาจารย์ที่ปรึกษาคนอื่นอยู่แล้ว: :students',
        'advisor_not_assigned' => 'นิสิตไม่ได้อยู่ในที่ปรึกษาของอาจารย์ท่านนี้แล้ว: :students',
        'advisor_not_in_curriculum' => 'อาจารย์ที่ปรึกษาไม่อยู่ในรายชื่ออาจารย์ของหลักสูตรนี้',
        'entry_year_calendar_mismatch' => 'ปีการศึกษาที่เข้าศึกษาไม่สอดคล้องกับปฏิทินการศึกษาปัจจุบัน',
    ],

    'note' => [
        'not_found' => 'ไม่พบข้อมูลบันทึก',
        'delete_forbidden' => 'ลบได้เฉพาะบันทึกที่ตนเองสร้าง',
    ],

    'high_school' => [
        'not_found' => 'ไม่พบข้อมูลโรงเรียน',
    ],

    'import' => [
        'not_found' => 'ไม่พบรายการนำเข้าข้อมูล',
        'result_not_found' => 'ไม่พบไฟล์ผลลัพธ์การนำเข้าข้อมูล',
        'grade_job_timed_out' => 'นำเข้าเกรดนานเกิน :minutes นาที ระบบจึงหยุดงานนี้ กรุณาแบ่งไฟล์ให้เล็กลงแล้วนำเข้าอีกครั้ง',
        'grade_job_failed' => 'งานนำเข้าเกรดล้มเหลว',
        'grade_template_create_failed' => 'ไม่สามารถสร้างไฟล์แม่แบบนำเข้าผลการเรียนได้',
        'grade_type_missing' => 'ไม่พบประเภทการนำเข้าผลการเรียนที่เปิดใช้งาน',
        'grade_file_store_failed' => 'ไม่สามารถจัดเก็บไฟล์นำเข้าผลการเรียนได้',
        'student_type_missing' => 'ไม่พบประเภทการนำเข้าข้อมูลนิสิตที่เปิดใช้งาน',
        'student_template_create_failed' => 'ไม่สามารถสร้างไฟล์แม่แบบนำเข้าข้อมูลนิสิตได้',
        'student_data_missing' => 'ไม่มีข้อมูลสำหรับนำเข้า',
        'student_file_unreadable' => 'ไม่สามารถอ่านไฟล์ได้ กรุณาใช้ไฟล์ .xlsx ที่บันทึกจาก Excel เช่นไฟล์ Template',
        'file_unreadable' => 'ไม่สามารถอ่านไฟล์ได้ กรุณาใช้ไฟล์ .xlsx ที่บันทึกจาก Excel เช่นไฟล์ Template',
        'student_sheet_missing' => 'ไม่พบชีต :sheet ในไฟล์ Excel',
        'student_header_missing' => 'ไม่พบหัวตารางที่แถว 1-2 ในชีต :sheet',
        'student_header_invalid' => 'รูปแบบหัวตารางไม่ตรงกับแม่แบบนำเข้าข้อมูลนิสิต',
        'student_row_save_failed' => 'ไม่สามารถบันทึกข้อมูลลงฐานข้อมูลได้',
        'student_reference_missing' => 'ไม่พบ:label ":value" ในระบบ',
        'student_result_create_failed' => 'ไม่สามารถสร้างไฟล์ผลลัพธ์การนำเข้าได้',
        'student_row_failed' => 'แถว :row: :errors',
        'student_curriculum_unavailable' => 'หลักสูตรที่เลือกไม่มีอยู่หรือใช้งานไม่ได้แล้ว กรุณาเลือกใหม่',
        'student_study_plan_unavailable' => 'แผนการเรียนที่เลือกไม่อยู่ในหลักสูตรนี้หรือปิดใช้งานแล้ว กรุณาเลือกใหม่',
        'student_code_duplicate_in_file' => 'รหัสนิสิตซ้ำกับแถว :row ในไฟล์เดียวกัน',
        'student_id_card_duplicate_in_file' => 'เลขบัตรประชาชนซ้ำกับแถว :row ในไฟล์เดียวกัน',
        'student_stopped' => 'ระบบหยุดระหว่างนำเข้า (:reason) ทำไปแล้ว :done จาก :total แถว: สำเร็จ :success ไม่สำเร็จ :failed แถวที่เหลือยังไม่ได้นำเข้า ให้นำเข้าไฟล์เดิมอีกครั้ง แถวที่บันทึกแล้วจะเป็นการอัปเดต',
        'student_stopped_time_limit' => 'ใช้เวลานานเกินที่เซิร์ฟเวอร์กำหนด',
        'student_stopped_memory_limit' => 'หน่วยความจำของเซิร์ฟเวอร์ไม่พอ',
        'student_stopped_unknown' => 'เซิร์ฟเวอร์หยุดทำงานกะทันหัน',
        'grade_before_entry' => 'ปีการศึกษา :year ก่อนปีที่นิสิตเข้าศึกษา (:entry_year)',
        'grade_future_term' => ':term ยังไม่ถึง (ภาคการศึกษาปัจจุบันคือ :current_term)',
        'grade_future_year' => 'ปีการศึกษา :year ยังไม่ถึง (ปีการศึกษาปัจจุบันคือ :current_year)',
        'student_department_mismatch' => 'หลักสูตร :curriculum เป็นของภาควิชา:department ไม่ตรงกับภาควิชาที่เลือก',
        'student_entry_year_format' => 'ปีเข้าเรียน ต้องเป็นปี พ.ศ. 4 หลัก เช่น 2569',
        'student_entry_year_future' => 'ปีเข้าเรียน :entry_year เกินปีการศึกษาปัจจุบัน (:current_year)',
        'student_entry_year_before_curriculum' => 'ปีเข้าเรียน :entry_year ก่อนปีที่หลักสูตร :curriculum เริ่มใช้ (:start_year) กรุณาเลือกหลักสูตรที่นิสิตเข้าศึกษา',
        'student_entry_year_after_curriculum' => 'ปีเข้าเรียน :entry_year หลังปีที่หลักสูตร :curriculum ปิดรับ (:end_year)',
        'student_study_year_over_limit' => 'สถานะกำลังศึกษา แต่ปีเข้าเรียน :entry_year ทำให้เป็นชั้นปีที่ :study_year เกินระยะเวลาศึกษาสูงสุด :max_years ปี',
        'student_graduated_too_early' => 'สถานะจบการศึกษา แต่ปีเข้าเรียน :entry_year เพิ่งถึงชั้นปีที่ :study_year (ต้องถึงชั้นปีที่ :min_year ขึ้นไป)',
        'student_code_entry_year_mismatch' => 'รหัสนิสิต :student_code ไม่ตรงกับปีเข้าเรียน :entry_year (รหัสควรขึ้นต้นด้วย :prefix)',
        'student_failed' => 'ไม่สามารถนำเข้าข้อมูลได้',
    ],

    'grade_calculation' => [
        'student_only' => 'เฉพาะนิสิตเท่านั้นที่สามารถบันทึกการคำนวณเกรดได้',
        'role_forbidden' => 'บทบาทนี้ไม่มีสิทธิ์ใช้งานการคำนวณเกรด',
        'student_required' => 'กรุณาระบุข้อมูลนิสิต',
    ],

    'sync' => [
        'master_data_failed' => 'ไม่สามารถซิงก์ข้อมูลพื้นฐานได้',
        'academic_calendar_failed' => 'ไม่สามารถซิงก์ปฏิทินการศึกษาได้',
        'student_academic_period_failed' => 'ไม่สามารถซิงก์ชั้นปีและภาคการศึกษาของนิสิตได้',
        'study_plan_failed' => 'ไม่สามารถซิงก์แผนการเรียนได้',
        'study_plan_running' => 'แผนการเรียนนี้กำลัง Sync อยู่ กรุณารอให้เสร็จก่อน',
        'study_plan_not_in_curriculum' => 'ไม่พบแผนการเรียนที่เลือกในหลักสูตรนี้',
    ],

    'mock_login' => [
        'user_not_found' => 'ไม่พบผู้ใช้จำลองรหัส :nontri_id ในไฟล์ resources/mocks/mock-login.json',
        'student_not_found' => 'ไม่พบนิสิตรหัส :student_code ในตาราง students',
        'file_unreadable' => 'ไม่สามารถอ่านไฟล์ resources/mocks/mock-login.json ได้',
        'file_invalid' => 'รูปแบบไฟล์ resources/mocks/mock-login.json ไม่ถูกต้อง',
    ],
];
