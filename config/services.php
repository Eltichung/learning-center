<?php

return [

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

    'bank' => [
        'code' => env('BANK_CODE', 'VCB'),
        'account' => env('BANK_ACCOUNT', '0000000000'),
        'name' => env('BANK_NAME', 'TEN CHU TAI KHOAN'),
    ],

    // Zalo Bot Platform — mỗi giáo viên dùng bot token riêng.
    'zalo' => [
        'base' => env('ZALO_BOT_API_BASE', 'https://bot-api.zaloplatforms.com'),
        'timeout' => (int) env('ZALO_BOT_TIMEOUT', 8),
    ],

    // Telegram — 1 bot báo cho admin: đăng ký mới, nạp tiền, góp ý.
    'telegram' => [
        'admin_bot_token' => env('TELEGRAM_ADMIN_BOT_TOKEN'),
        'admin_chat_id' => env('TELEGRAM_ADMIN_CHAT_ID'),
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 8),
    ],

];
