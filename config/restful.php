<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Personal Access Tokens
    |--------------------------------------------------------------------------
    */

    'token' => [
        'ignore_empty_updates' => env('RESTFUL_IGNORE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    */

    'log' => [
        'enabled' => env('RESTFUL_LOGGING', false),
        'except' => [],
        'redact' => [],
        'max_bytes' => (int) env('RESTFUL_LOG_MAX_BYTES', 16384),
        'retention_days' => env('RESTFUL_LOG_RETENTION_DAYS'),
    ],

];
