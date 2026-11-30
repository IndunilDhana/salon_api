<?php

namespace App\Modules\Business\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WhatsAppBookingSettingsController extends Controller
{
    public function show(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $settings = DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->first();

        return ['data' => [
            'configured' => (bool) $settings,
            'connection_status' => $this->currentStatus($settings),
            'connection_type' => $settings?->connection_type,
            'phone_number' => $settings?->phone_number,
            'enabled' => (bool) ($settings?->enabled ?? true),
            'waba_id' => $settings?->waba_id,
            'phone_number_id' => $settings?->phone_number_id,
            'appointment_duration_minutes' => (int) ($settings?->appointment_duration_minutes ?? 30),
            'opening_time' => substr((string) ($settings?->opening_time ?? '09:00:00'), 0, 5),
            'closing_time' => substr((string) ($settings?->closing_time ?? '18:00:00'), 0, 5),
            'webhook_subscribed' => (bool) ($settings?->is_webhook_subscribed ?? false),
            'token_expires_at' => $settings?->token_expires_at,
            'connected_at' => $settings?->connected_at,
            'last_webhook_received_at' => $settings?->last_webhook_received_at,
            'webhook_url' => rtrim((string) config('app.url'), '/') . '/api/v1/webhooks/whatsapp',
            'webhook_ready' => filled(config('whatsapp.webhook_verify_token')) && filled(config('whatsapp.app_secret')),
        ]];
    }

    public function update(Request $request): array
    {
        $tenantId = app(TenantContext::class)->id();
        $data = $request->validate([
            'appointment_duration_minutes' => ['required', 'integer', 'between:15,240'],
            'opening_time' => ['required', 'date_format:H:i'],
            'closing_time' => ['required', 'date_format:H:i', 'after:opening_time'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $existing = DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->first();
        abort_unless($existing && $this->currentStatus($existing) === 'connected', 409, 'Connect WhatsApp with Meta before changing booking settings.');
        if (($data['enabled'] ?? true) && (! $existing->is_webhook_subscribed
            || ! filled(config('whatsapp.webhook_verify_token')) || ! filled(config('whatsapp.app_secret')))) {
            abort(409, 'Configure and subscribe the WhatsApp webhook before enabling bookings.');
        }
        DB::connection('central')->table('business_whatsapp_settings')->where('id', $existing->id)->update([
            'appointment_duration_minutes' => $data['appointment_duration_minutes'],
            'opening_time' => $data['opening_time'],
            'closing_time' => $data['closing_time'],
            'enabled' => (bool) ($data['enabled'] ?? true),
            'updated_at' => now(),
        ]);

        return ['data' => ['saved' => true]];
    }

    private function currentStatus(?object $settings): string
    {
        if (! $settings) {
            return 'disconnected';
        }
        if ($settings->connection_status === 'connected' && $settings->token_expires_at
            && now()->greaterThanOrEqualTo($settings->token_expires_at)) {
            return 'reauthorization_required';
        }

        return $settings->connection_status ?? 'disconnected';
    }
}
