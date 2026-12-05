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

    'payment_webhooks' => [
        'secret' => env('PAYMENT_WEBHOOK_SECRET'),
    ],

    'fcm' => [
        'driver' => env('FCM_DRIVER', 'log_sandbox'),
        'project_id' => env('FCM_PROJECT_ID'),
        'server_key' => env('FCM_SERVER_KEY'),
    ],

    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log_sandbox'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log_sandbox'),
        'sender_id' => env('SMS_SENDER_ID', 'JAGATE'),
        'api_key' => env('SMS_API_KEY'),
    ],

];
