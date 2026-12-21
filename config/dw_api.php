<?php

return [
    'api_key' => env('DW_API_KEY'),
    'default_per_page' => (int) env('DW_API_DEFAULT_PER_PAGE', 200),
    'max_per_page' => (int) env('DW_API_MAX_PER_PAGE', 500),
];
