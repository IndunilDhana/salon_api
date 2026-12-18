<?php

namespace App\Modules\Business\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppBookingSettingsController extends Controller
{
    public function show(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $settings = config('whatsapp.mode') === 'shared'
            ? $this->ensureSharedSettings($tenantId)
            : DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->first();

        $history = config('whatsapp.mode') === 'shared'
            ? DB::connection('central')->table('whatsapp_booking_salon_switch_history as h')
                ->leftJoin('tenants as from_tenant', 'from_tenant.id', '=', 'h.from_tenant_id')
                ->leftJoin('tenants as to_tenant', 'to_tenant.id', '=', 'h.to_tenant_id')
                ->where(function ($query) use ($tenantId) {
                    $query->where('h.from_tenant_id', $tenantId)->orWhere('h.to_tenant_id', $tenantId);
                })
                ->orderByDesc('h.created_at')->limit(30)
                ->get(['h.customer_wa_id', 'h.action', 'h.shop_code', 'h.created_at', 'from_tenant.name as from_salon', 'to_tenant.name as to_salon'])
            : collect();
        $sharedReady = config('whatsapp.mode') === 'shared' && $this->sharedConfigReady();
        $sharedNumber = preg_replace('/\D+/', '', (string) config('whatsapp.shared_number'));
        $shopCode = $settings?->shop_code;

        return ['data' => [
            'configured' => config('whatsapp.mode') === 'shared' ? $sharedReady : (bool) $settings,
            'mode' => config('whatsapp.mode', 'embedded_signup'),
            'connection_status' => config('whatsapp.mode') === 'shared'
                ? ($sharedReady ? 'connected' : 'disconnected') : $this->currentStatus($settings),
            'connection_type' => config('whatsapp.mode') === 'shared' ? 'shared_platform' : $settings?->connection_type,
            'phone_number' => config('whatsapp.mode') === 'shared'
                ? ($sharedNumber !== '' ? '+' . $sharedNumber : null) : $settings?->phone_number,
            'enabled' => (bool) ($settings?->enabled ?? false),
            'waba_id' => config('whatsapp.mode') === 'shared' ? config('whatsapp.waba_id') : $settings?->waba_id,
            'phone_number_id' => config('whatsapp.mode') === 'shared' ? config('whatsapp.phone_number_id') : $settings?->phone_number_id,
            'shop_code' => $shopCode,
            'shared_whatsapp_number' => $sharedNumber !== '' ? $sharedNumber : null,
            'click_to_chat_url' => $shopCode && $sharedNumber !== ''
                ? 'https://wa.me/' . $sharedNumber . '?text=' . rawurlencode($shopCode) : null,
            'customer_history' => $history,
            'appointment_duration_minutes' => (int) ($settings?->appointment_duration_minutes ?? 30),
            'opening_time' => substr((string) ($settings?->opening_time ?? '09:00:00'), 0, 5),
            'closing_time' => substr((string) ($settings?->closing_time ?? '18:00:00'), 0, 5),
            'webhook_subscribed' => (bool) ($settings?->is_webhook_subscribed ?? false),
            'token_expires_at' => $settings?->token_expires_at,
            'connected_at' => $settings?->connected_at,
            'last_webhook_received_at' => $settings?->last_webhook_received_at,
            'webhook_url' => rtrim((string) config('app.url'), '/') . '/api/v1/webhooks/whatsapp',
            'webhook_ready' => config('whatsapp.mode') === 'shared'
                ? $this->sharedConfigReady()
                : (filled(config('whatsapp.webhook_verify_token')) && filled(config('whatsapp.app_secret'))),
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
        if (config('whatsapp.mode') === 'shared') {
            $existing = $this->ensureSharedSettings($tenantId);
            $shouldEnable = (bool) ($data['enabled'] ?? $existing->enabled);
            if ($shouldEnable && ! $this->sharedConfigReady()) {
                abort(409, 'The shared WhatsApp Cloud API connection is not configured on the server yet.');
            }
            if ($shouldEnable) {
                $this->subscribeSharedWebhook();
            }
            DB::connection('central')->table('business_whatsapp_settings')->where('id', $existing->id)->update([
                'appointment_duration_minutes' => $data['appointment_duration_minutes'],
                'opening_time' => $data['opening_time'],
                'closing_time' => $data['closing_time'],
                'enabled' => $shouldEnable,
                'is_webhook_subscribed' => $shouldEnable,
                'updated_at' => now(),
            ]);

            return ['data' => ['saved' => true, 'enabled' => $shouldEnable]];
        }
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

    private function ensureSharedSettings(string $tenantId): object
    {
        $table = DB::connection('central')->table('business_whatsapp_settings');
        $settings = $table->where('tenant_id', $tenantId)->first();
        $shopCode = $settings?->shop_code ?: $this->newShopCode();
        $number = preg_replace('/\D+/', '', (string) config('whatsapp.shared_number'));
        $ready = $this->sharedConfigReady();
        $now = now();
        $values = [
            'tenant_id' => $tenantId,
            'waba_id' => (string) config('whatsapp.waba_id') ?: null,
            'phone_number_id' => (string) config('whatsapp.phone_number_id') ?: null,
            'phone_number' => $number !== '' ? '+' . $number : null,
            'access_token' => null,
            'token_expires_at' => null,
            'connection_type' => 'shared_platform',
            'connection_status' => $ready ? 'connected' : 'disconnected',
            'is_webhook_subscribed' => $ready && (bool) ($settings?->is_webhook_subscribed ?? false),
            'enabled' => $ready && $settings?->connection_type === 'shared_platform'
                ? (bool) $settings->enabled : false,
            'shop_code' => $shopCode,
            'connected_at' => $ready ? ($settings?->connected_at ?? $now) : null,
            'updated_at' => $now,
        ];

        if ($settings) {
            $table->where('id', $settings->id)->update($values);

            return $table->where('id', $settings->id)->first();
        }

        $values += [
            'id' => (string) Str::uuid(),
            'appointment_duration_minutes' => 30,
            'opening_time' => '09:00:00',
            'closing_time' => '18:00:00',
            'enabled' => false,
            'created_at' => $now,
        ];
        $table->insert($values);

        return $table->where('tenant_id', $tenantId)->first();
    }

    private function newShopCode(): string
    {
        do {
            $code = 'SLN-' . strtoupper(bin2hex(random_bytes(4)));
        } while (DB::connection('central')->table('business_whatsapp_settings')->where('shop_code', $code)->exists());

        return $code;
    }

    private function sharedConfigReady(): bool
    {
        return filled(config('whatsapp.shared_number'))
            && filled(config('whatsapp.phone_number_id'))
            && filled(config('whatsapp.waba_id'))
            && filled(config('whatsapp.access_token'))
            && filled(config('whatsapp.app_id'))
            && filled(config('whatsapp.app_secret'))
            && filled(config('whatsapp.webhook_verify_token'));
    }

    private function subscribeSharedWebhook(): void
    {
        $base = 'https://graph.facebook.com/' . config('whatsapp.graph_api_version', 'v27.0');
        $token = (string) config('whatsapp.access_token');
        $wabaId = (string) config('whatsapp.waba_id');

        try {
            $phones = Http::withToken($token)->acceptJson()->timeout(20)
                ->get($base . '/' . $wabaId . '/phone_numbers', [
                    'fields' => 'id,display_phone_number,platform_type',
                ])->throw()->json('data', []);
            $phone = collect($phones)->first(fn ($item) =>
                (string) data_get($item, 'id') === (string) config('whatsapp.phone_number_id')
            );
            $expectedNumber = preg_replace('/\D+/', '', (string) config('whatsapp.shared_number'));
            $actualNumber = preg_replace('/\D+/', '', (string) data_get($phone, 'display_phone_number', ''));
            if (! $phone || $actualNumber === '' || ! hash_equals($expectedNumber, $actualNumber)) {
                throw new \RuntimeException('The shared number does not match the configured WABA phone number.');
            }
            if ((data_get($phone, 'platform_type') ?? 'CLOUD_API') !== 'CLOUD_API') {
                throw new \RuntimeException('The shared phone number is not registered on WhatsApp Cloud API.');
            }

            $subscribed = Http::withToken($token)->acceptJson()->timeout(20)
                ->post($base . '/' . $wabaId . '/subscribed_apps')->throw()->json('success');
            if ($subscribed !== true) {
                throw new \RuntimeException('Meta did not confirm the webhook subscription.');
            }
            $apps = Http::withToken($token)->acceptJson()->timeout(20)
                ->get($base . '/' . $wabaId . '/subscribed_apps')->throw()->json('data', []);
            $appId = (string) config('whatsapp.app_id');
            $verified = collect($apps)->contains(fn ($app) =>
                (string) data_get($app, 'whatsapp_business_api_data.id', data_get($app, 'id')) === $appId
            );
            if (! $verified) {
                throw new \RuntimeException('Meta did not return the Salon app in the webhook subscriptions.');
            }
        } catch (Throwable $exception) {
            Log::warning('Shared WhatsApp webhook subscription failed.', [
                'waba_id' => $wabaId,
                'exception' => $exception->getMessage(),
            ]);
            abort(422, 'Could not subscribe the shared WhatsApp account to webhooks. Check its token, permissions, and Meta webhook setup.');
        }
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
