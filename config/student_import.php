<?php

/*
|--------------------------------------------------------------------------
| Student import limits
|--------------------------------------------------------------------------
|
| Study years are counted the way the system counts them: the academic year
| of the current calendar term minus the entry year, plus one. A level the
| curriculum in CMIS does not name, or a curriculum with no duration, skips
| the check that needs it.
|
*/

return [

    // How long one import request may run, in seconds; 0 means no limit, so
    // a large file is not cut off half-way. A proxy in front of PHP may still
    // stop waiting sooner; the import then carries on and its history entry
    // shows the result.
    'max_seconds' => (int) env('STUDENT_IMPORT_MAX_SECONDS', 0),

    // The highest study year a student who is still studying can be in.
    // null means twice the curriculum's duration (8 years for a 4-year
    // bachelor's curriculum).
    'max_study_years' => [
        'bachelor' => null,
        'master' => 5,
        'doctorate' => 8,
    ],

    // The lowest study year a graduated student can have reached. null means
    // the curriculum's duration (year 4 of a 4-year bachelor's curriculum).
    'min_graduation_study_years' => [
        'bachelor' => null,
        'master' => 1,
        'doctorate' => 2,
    ],

];
