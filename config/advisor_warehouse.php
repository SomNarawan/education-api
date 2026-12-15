<?php

/*
 * Settings of `php artisan warehouse:sync`, which copies the students, grades
 * and plan status of Education into student_dw.
 */

return [
    // Optional "EDUCATION-CURRICULUM-CODE:WAREHOUSE-CURRICULUM-CODE" pairs, separated by commas. A student the
    // warehouse does not know yet gets the curriculum of the same department and year as CMIS gives; a pair
    // listed here decides before that.
    'curriculum_codes' => collect(explode(',', (string) env('ADVISOR_DW_CURRICULUM_MAP', '')))
        ->mapWithKeys(function (string $pair): array {
            [$education, $warehouse] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');

            return $education !== '' && $warehouse !== '' ? [$education => $warehouse] : [];
        })
        ->all(),
];
