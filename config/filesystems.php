<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'mjkp_legacy' => [
            'driver' => 'local',
            'root' => env('MJKP_LEGACY_WEB_ROOT', 'O:\\Projects\\mjkp\\web'),
            'throw' => false,
            'report' => false,
        ],

        'osc_minutes' => [
            'driver' => 'local',
            'root' => base_path('output/osc-minutes'),
            'throw' => false,
            'report' => false,
        ],

        'osc_papers' => [
            'driver' => 'local',
            'root' => base_path('output/osc-papers'),
            'throw' => false,
            'report' => false,
        ],

        'jkppp_landskap' => [
            'driver' => 'local',
            'root' => base_path('output/jkppp-landskap'),
            'throw' => false,
            'report' => false,
        ],

        'bantahan_hearings' => [
            'driver' => 'local',
            'root' => base_path('output/bantahan-hearings'),
            'throw' => false,
            'report' => false,
        ],

        'surat_agensi' => [
            'driver' => 'local',
            'root' => base_path('output/agency-clearances'),
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
