<?php

/*
 * Settings of `php artisan warehouse:sync`, which copies the students, grades
 * and plan status of Education into student_dw.
 */

return [
    // "EDUCATION-CURRICULUM-CODE:WAREHOUSE-CURRICULUM-CODE" pairs, separated by commas. A student the warehouse
    // does not know yet is copied only when its Education curriculum is listed here.
    'curriculum_codes' => collect(explode(',', (string) env('ADVISOR_DW_CURRICULUM_MAP', '')))
        ->mapWithKeys(function (string $pair): array {
            [$education, $warehouse] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');

            return $education !== '' && $warehouse !== '' ? [$education => $warehouse] : [];
        })
        ->all(),
];
