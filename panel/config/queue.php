<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 默认队列连接名称
    |--------------------------------------------------------------------------
    |
    | Laravel 的队列通过单一统一 API 支持多种后端，让你能以完全相同的
    | 语法便捷访问每个后端。默认队列连接定义如下。
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | 队列连接
    |--------------------------------------------------------------------------
    |
    | 此处可配置应用使用的每个队列后端的连接选项。为 Laravel 支持的每个
    | 后端都提供了示例配置。你也可自由添加更多。
    |
    | 驱动："sync"、"database"、"beanstalkd"、"sqs"、"redis"、
    |       "deferred"、"background"、"failover"、"null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // 比最长的任务（一次 Laravel 部署）更长，因此运行中的任务
            // 绝不会被交给第二个工作进程。
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 2000),
            'after_commit' => false,
        ],

        // 备份和还原可能持续数小时；它们有自己的工作进程：
        // php artisan queue:work backups --queue=backups
        'backups' => [
            'driver' => env('BACKUP_QUEUE_DRIVER', env('QUEUE_CONNECTION', 'database') === 'sync' ? 'sync' : 'database'),
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => 'backups',
            'retry_after' => 43500,
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 2000),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | 任务批处理
    |--------------------------------------------------------------------------
    |
    | 以下选项配置存储任务批处理信息的数据库和表。这些选项可改为应用
    | 已定义的任何数据库连接和表。
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | 失败的队列任务
    |--------------------------------------------------------------------------
    |
    | 这些选项配置失败队列任务的记录行为，以便你控制失败任务的存储方式和
    | 位置。Laravel 内置支持将失败任务存储在简单文件或数据库中。
    |
    | 支持的驱动："database-uuids"、"dynamodb"、"file"、"null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'failed_jobs',
    ],

];
