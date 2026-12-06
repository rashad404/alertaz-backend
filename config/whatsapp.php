<?php

return [
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v27.0'),
    'utility_usd' => (float) env('WHATSAPP_UTILITY_USD', 0.0212),
    'marketing_usd' => (float) env('WHATSAPP_MARKETING_USD', 0.086),
    'usd_azn' => (float) env('WHATSAPP_USD_AZN', 1.70),
    'tracking_url' => env('MESSAGE_TRACKING_URL', 'https://alert.az/r'),
];
