<?php

return [
    'komerce' => [
        'env' => env('KOMERCE_ENV', 'sandbox'),
        'payment_key' => env('KOMERCE_PAYMENT_KEY'),
        'callback_key' => env('KOMERCE_CALLBACK_KEY'),
        'delivery_key' => env('KOMERCE_DELIVERY_KEY'),
        'delivery_base_url' => env('KOMERCE_DELIVERY_BASE_URL', env('KOMERCE_ENV', 'sandbox') === 'production' ? 'https://api.collaborator.komerce.id' : 'https://api-sandbox.collaborator.komerce.id'),
        'payment_base_url' => env('KOMERCE_PAYMENT_BASE_URL', env('KOMERCE_ENV', 'sandbox') === 'production' ? 'https://api.collaborator.komerce.id/user' : 'https://api-sandbox.collaborator.komerce.id/user'),
        'shipper_phone' => env('KOMERCE_SHIPPER_PHONE'),
        'shipper_email' => env('KOMERCE_SHIPPER_EMAIL'),
        'timeout' => env('KOMERCE_TIMEOUT', 10),
    ],
    'rajaongkir' => [
        'cost_key' => env('RAJAONGKIR_COST_KEY'),
        'domestic_origin' => env('RAJAONGKIR_DOMESTIC_ORIGIN'),
        'district_origin' => env('RAJAONGKIR_DISTRICT_ORIGIN'),
        'international_origin' => env('RAJAONGKIR_INTERNATIONAL_ORIGIN'),
        'domestic_couriers' => env('RAJAONGKIR_DOMESTIC_COURIERS', 'jne'),
        'international_couriers' => env('RAJAONGKIR_INTERNATIONAL_COURIERS'),
    ],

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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/auth/google/callback',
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
