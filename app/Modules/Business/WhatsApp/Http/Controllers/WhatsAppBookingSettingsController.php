<?php

namespace App\Modules\Business\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class WhatsAppBookingSettingsController extends Controller
{
    public function show(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $settings = DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->first();

        return ['data' => [
            'configured' => (bool) $settings,
            'enabled' => (bool) ($settings?->enabled ?? true),
            'waba_id' => $settings?->waba_id,
            'phone_number_id' => $settings?->phone_number_id,
            'appointment_duration_minutes' => (int) ($settings?->appointment_duration_minutes ?? 30),
            'opening_time' => substr((string) ($settings?->opening_time ?? '09:00:00'), 0, 5),
            'closing_time' => substr((string) ($settings?->closing_time ?? '18:00:00'), 0, 5),
            'webhook_url' => rtrim((string) config('app.url'), '/') . '/api/v1/webhooks/whatsapp',
            'webhook_ready' => filled(config('whatsapp.webhook_verify_token')) && filled(config('whatsapp.app_secret')),
        ]];
    }

    public function update(Request $request): array
    {
        $tenantId = app(TenantContext::class)->id();
        $existing = DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->first();
        $data = $request->validate([
            'waba_id' => ['required', 'string', 'max:80'],
            'phone_number_id' => ['required', 'string', 'max:80', Rule::unique('central.business_whatsapp_settings', 'phone_number_id')->ignore($existing?->id)],
            'access_token' => [$existing ? 'nullable' : 'required', 'string', 'min:20', 'max:5000'],
            'appointment_duration_minutes' => ['required', 'integer', 'between:15,240'],
            'opening_time' => ['required', 'date_format:H:i'],
            'closing_time' => ['required', 'date_format:H:i', 'after:opening_time'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $token = trim((string) ($data['access_token'] ?? ''));
        unset($data['access_token']);
        $row = [
            'tenant_id' => $tenantId,
            'waba_id' => trim($data['waba_id']),
            'phone_number_id' => trim($data['phone_number_id']),
            'appointment_duration_minutes' => $data['appointment_duration_minutes'],
            'opening_time' => $data['opening_time'],
            'closing_time' => $data['closing_time'],
            'enabled' => (bool) ($data['enabled'] ?? true),
            'updated_at' => now(),
        ];
        if ($token !== '') {
            $row['access_token'] = Crypt::encryptString($token);
        }

        if ($existing) {
            DB::connection('central')->table('business_whatsapp_settings')->where('id', $existing->id)->update($row);
        } else {
            $row['id'] = (string) Str::uuid();
            $row['created_at'] = now();
            DB::connection('central')->table('business_whatsapp_settings')->insert($row);
        }

        return ['data' => ['saved' => true]];
    }
}
