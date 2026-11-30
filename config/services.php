<?php

return [
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim(env('APP_URL', 'http://localhost:8000'), '/').'/portal/google/callback'),
    ],
    'mbsp_staff' => [
        'url' => env('MBSP_STAFF_API_URL', ''),
        'basic_username' => env('MBSP_STAFF_API_BASIC_USERNAME', ''),
        'basic_password' => env('MBSP_STAFF_API_BASIC_PASSWORD', ''),
        'api_key' => env('MBSP_STAFF_API_KEY', ''),
        'api_token' => env('MBSP_STAFF_API_TOKEN', ''),
        'password_mode' => env('MBSP_STAFF_API_PASSWORD_MODE', 'md5'),
        'ca_bundle' => env('MBSP_STAFF_API_CA_BUNDLE', ''),
    ],
    // MBSP staff directory (JTMK "join_staff/staff"): staff number to name, post, department, status, email.
    'mbsp_staff_directory' => [
        'url' => env('MBSP_STAFF_DIRECTORY_URL', ''),
        'basic_username' => env('MBSP_STAFF_DIRECTORY_BASIC_USERNAME', ''),
        'basic_password' => env('MBSP_STAFF_DIRECTORY_BASIC_PASSWORD', ''),
        'api_key' => env('MBSP_STAFF_DIRECTORY_KEY', ''),
        'api_token' => env('MBSP_STAFF_DIRECTORY_TOKEN', ''),
        'ca_bundle' => env('MBSP_STAFF_DIRECTORY_CA_BUNDLE', ''),
        // MBSP KODJABATANSTAFF of Jabatan Perancang Bandar; blank = learn it from the reference officer below.
        'jpbd_department_code' => env('MBSP_STAFF_DIRECTORY_JPBD_CODE', ''),
        // Staff number of one serving officer per iNDECS department, used to learn that department's MBSP code.
        'reference_staff' => [
            'JPBD' => env('MBSP_STAFF_DIRECTORY_REF_JPBD', ''),
            'JBANG' => env('MBSP_STAFF_DIRECTORY_REF_JBANG', ''),
            'JLAND' => env('MBSP_STAFF_DIRECTORY_REF_JLAND', ''),
            'JKEJ' => env('MBSP_STAFF_DIRECTORY_REF_JKEJ', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 120),
    ],

];
