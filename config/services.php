<?php

return [

    'desktop' => [
        'local' => filter_var(env('LOCAL_DESKTOP', false), FILTER_VALIDATE_BOOL),
        'installer_url' => env('DESKTOP_INSTALLER_URL', 'https://github.com/DevKurtz/Ogami_Label/releases/latest/download/Ogami-Label-Studio-Setup.exe'),
    ],

    'paymongo' => [
        'mode' => env('PAYMONGO_MODE', 'disabled'),
        'secret_key' => env('PAYMONGO_SECRET_KEY'),
        'public_key' => env('PAYMONGO_PUBLIC_KEY'),
        'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET'),
        'api_url' => 'https://api.paymongo.com/v1',
    ],

    'firebase' => [
        'service_account_base64' => env('FIREBASE_SERVICE_ACCOUNT_BASE64'),
    ],

    'pusher' => [
        'app_id' => env('PUSHER_APP_ID'),
        'key' => env('PUSHER_APP_KEY'),
        'secret' => env('PUSHER_APP_SECRET'),
        'cluster' => env('PUSHER_APP_CLUSTER', 'ap1'),
    ],

    'ogami_support' => [
        'email' => env('OGAMI_SUPPORT_EMAIL', 'demesakurtdaryl@gmail.com'),
        'phones' => ['09085292366', '09666591797'],
        'facebook_name' => 'Kurt Daryl DE Mesa',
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

];
