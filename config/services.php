<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'qris' => [
        'driver' => env('QRIS_GATEWAY_DRIVER', 'mock'),
        'webhook_secret' => env('QRIS_WEBHOOK_SECRET', env('PAYMENT_GATEWAY_WEBHOOK_SECRET', 'pos_default_secret_token_123')),
        'master_merchant_id' => env('QRIS_MASTER_MERCHANT_ID', 'ID.CO.RIPOS.MASTER'),
        'master_nmid_prefix' => env('QRIS_MASTER_NMID_PREFIX', 'ID1026'),
        'default_mdr_rate' => (float) env('QRIS_DEFAULT_MDR_RATE', 0.70),
        'auto_approve_mock' => (bool) env('QRIS_AUTO_APPROVE_MOCK', false),
        'transfer_fee' => (float) env('QRIS_SETTLEMENT_TRANSFER_FEE', 2500),
    ],

];
