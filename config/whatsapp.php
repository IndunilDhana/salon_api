<?php

return [
    'mode' => env('WHATSAPP_MODE', 'embedded_signup'),
    'app_id' => env('WHATSAPP_APP_ID', '2069766943740525'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'config_id' => env('WHATSAPP_CONFIG_ID'),
    'graph_api_version' => env('WHATSAPP_GRAPH_API_VERSION', 'v27.0'),
    'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    'waba_id' => env('WHATSAPP_WABA_ID'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    'single_tenant_slug' => env('WHATSAPP_SINGLE_TENANT_SLUG'),
];
