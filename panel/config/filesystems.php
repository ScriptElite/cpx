<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 默认文件系统磁盘
    |--------------------------------------------------------------------------
    |
    | 此处可指定框架应使用的默认文件系统磁盘。"local" 磁盘以及各种基于云
    | 的磁盘都可供应用用于文件存储。
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | 文件系统磁盘
    |--------------------------------------------------------------------------
    |
    | 下方可按需配置任意数量的文件系统磁盘，甚至可为同一驱动配置多个
    | 磁盘。此处为大多数受支持的存储驱动配置了示例以供参考。
    |
    | 支持的驱动："local"、"ftp"、"sftp"、"s3"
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
    | 符号链接
    |--------------------------------------------------------------------------
    |
    | 此处可配置执行 `storage:link` Artisan 命令时将创建的符号链接。
    | 数组键应为链接的位置，值应为其目标。
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
