<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 默认邮件发送器
    |--------------------------------------------------------------------------
    |
    | 此选项控制用于发送所有电子邮件的默认邮件发送器，除非在发送消息时
    | 显式指定其他邮件发送器。所有额外的邮件发送器可在 "mailers" 数组中
    | 配置。此处提供了每种邮件发送器的示例。
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | 邮件发送器配置
    |--------------------------------------------------------------------------
    |
    | 此处可配置应用使用的所有邮件发送器及其各自的设置。已为你配置了
    | 若干示例，你可按应用需要自由添加自己的配置。
    |
    | Laravel 支持多种可用于投递电子邮件的邮件“传输”驱动。你可在下方
    | 为邮件发送器指定所使用的驱动。还可按需添加其他邮件发送器。
    |
    | 支持："smtp"、"sendmail"、"mailgun"、"ses"、"ses-v2"、
    |       "postmark"、"resend"、"log"、"array"、
    |       "failover"、"roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | 全局“发件人”地址
    |--------------------------------------------------------------------------
    |
    | 你可能希望应用发送的所有邮件都从同一地址发出。此处可指定一个名称
    | 和地址，作为应用发送的所有邮件的全局设置。
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
