<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    require __DIR__.'/api/auth.php';
    require __DIR__.'/api/notifications.php';

    Route::get('webhooks/whatsapp', [\App\Modules\Business\WhatsApp\Http\Controllers\WhatsAppWebhookController::class, 'verify']);
    Route::post('webhooks/whatsapp', [\App\Modules\Business\WhatsApp\Http\Controllers\WhatsAppWebhookController::class, 'receive']);

    Route::middleware('auth:sanctum')->group(function () {
        require __DIR__.'/api/platform.php';
        require __DIR__.'/api/business.php';
    });
});
