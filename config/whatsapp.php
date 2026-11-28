<?php

return [
    'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'graph_api_version' => env('WHATSAPP_GRAPH_API_VERSION', 'v27.0'),
];
