<?php

namespace App\Modules\Business\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Tenancy\TenantContext;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class WhatsAppEmbeddedSignupController extends Controller
{
    public function config(): array
    {
        $mode = (string) config('whatsapp.mode', 'embedded_signup');
        $tenant = Tenant::find(app(TenantContext::class)->id());
        $singleTenantConfigured = filled(config('whatsapp.single_tenant_slug'));
        $singleTenantAssigned = $singleTenantConfigured
            && $tenant?->slug === config('whatsapp.single_tenant_slug');
        $baseReady = filled(config('whatsapp.app_id'))
            && filled(config('whatsapp.app_secret'))
            && filled(config('whatsapp.webhook_verify_token'));
        $sharedReady = filled(config('whatsapp.shared_number'))
            && filled(config('whatsapp.waba_id'))
            && filled(config('whatsapp.phone_number_id'))
            && filled(config('whatsapp.access_token'))
            && filled(config('whatsapp.app_id'))
            && filled(config('whatsapp.app_secret'))
            && filled(config('whatsapp.webhook_verify_token'));
        $ready = $mode === 'shared'
            ? $sharedReady
            : ($mode === 'single'
            ? $baseReady
                && filled(config('whatsapp.waba_id'))
                && filled(config('whatsapp.phone_number_id'))
                && filled(config('whatsapp.access_token'))
                && $singleTenantAssigned
                : $baseReady && filled(config('whatsapp.config_id')));

        return ['data' => [
            'mode' => in_array($mode, ['single', 'shared'], true) ? $mode : 'embedded_signup',
            'app_id' => in_array($mode, ['single', 'shared'], true) ? null : config('whatsapp.app_id'),
            'config_id' => in_array($mode, ['single', 'shared'], true) ? null : config('whatsapp.config_id'),
            'graph_api_version' => config('whatsapp.graph_api_version', 'v27.0'),
            'single_tenant_configured' => $mode === 'single' && $singleTenantConfigured,
            'single_tenant_assigned' => $mode === 'single' && $singleTenantAssigned,
            'ready' => $ready,
        ]];
    }

    public function start(Request $request): array
    {
        abort_unless(config('whatsapp.mode', 'embedded_signup') === 'embedded_signup', 409,
            'Meta account onboarding is disabled in shared-number mode.');
        $tenantId = app(TenantContext::class)->id();
        abort_unless($tenantId, 403, 'A salon must be selected.');
        abort_unless($this->config()['data']['ready'], 503, 'WhatsApp Embedded Signup is not configured yet.');

        DB::connection('central')->table('business_whatsapp_signup_sessions')->where('expires_at', '<', now())->delete();
        DB::connection('central')->table('business_whatsapp_signup_sessions')
            ->where('tenant_id', $tenantId)->whereNull('completed_at')->delete();

        $session = (string) Str::uuid();
        DB::connection('central')->table('business_whatsapp_signup_sessions')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'session_hash' => hash('sha256', $session),
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
        ]);

        return ['data' => ['signup_session' => $session]];
    }

    public function connect(Request $request): array
    {
        abort_unless(config('whatsapp.mode', 'embedded_signup') !== 'shared', 409,
            'Salons use the platform shared WhatsApp number in this mode.');
        if (config('whatsapp.mode', 'embedded_signup') === 'single') {
            return $this->connectConfiguredAccount();
        }

        $tenantId = app(TenantContext::class)->id();
        abort_unless($tenantId, 403, 'A salon must be selected.');
        $data = $request->validate([
            'code' => ['required', 'string', 'min:10', 'max:4096'],
            'waba_id' => ['required', 'string', 'regex:/^\d{5,40}$/'],
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,40}$/'],
            'expected_phone_number' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'signup_session' => ['required', 'uuid'],
            'flow_type' => ['required', 'in:FINISH,FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'],
            'registration_pin' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ]);

        $session = DB::connection('central')->table('business_whatsapp_signup_sessions')
            ->where('tenant_id', $tenantId)
            ->where('session_hash', hash('sha256', $data['signup_session']))
            ->whereNull('completed_at')->where('expires_at', '>', now())->first();
        abort_unless($session, 422, 'This Meta signup session expired. Start Connect with Meta again.');

        $existingNumber = DB::connection('central')->table('business_whatsapp_settings')
            ->where('phone_number_id', $data['phone_number_id'])->first();
        abort_if($existingNumber && (string) $existingNumber->tenant_id !== (string) $tenantId, 409,
            'This WhatsApp number is already connected to another salon.');
        $claimed = DB::connection('central')->table('business_whatsapp_signup_sessions')->where('id', $session->id)
            ->whereNull('completed_at')->where('expires_at', '>', now())
            ->update(['completed_at' => now()]);
        abort_unless($claimed, 409, 'This Meta signup was already processed. Start Connect with Meta again.');

        $base = 'https://graph.facebook.com/' . config('whatsapp.graph_api_version', 'v27.0');
        try {
            $tokenResponse = Http::acceptJson()->timeout(20)->get($base . '/oauth/access_token', [
                'client_id' => config('whatsapp.app_id'),
                'client_secret' => config('whatsapp.app_secret'),
                'code' => $data['code'],
            ])->throw()->json();
            $accessToken = (string) ($tokenResponse['access_token'] ?? '');
            if ($accessToken === '') {
                throw new RuntimeException('Meta did not return a business access token.');
            }

            $phone = $this->findPhone($base, $accessToken, $data['waba_id'], $data['phone_number_id']);
            if (! $phone) {
                abort(422, 'The selected phone number does not belong to the authorized WhatsApp account.');
            }
            $expectedPhone = preg_replace('/\D+/', '', $data['expected_phone_number']);
            $connectedPhone = preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? ''));
            abort_unless($connectedPhone !== '' && hash_equals($expectedPhone, $connectedPhone), 422,
                'The WhatsApp number you entered does not match the number selected in Meta.');

            $connectionType = $data['flow_type'] === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
                || ! empty($phone['is_on_biz_app'])
                ? 'business_app_coexistence' : 'cloud_api';
            if ($connectionType === 'cloud_api' && ($phone['platform_type'] ?? null) !== 'CLOUD_API') {
                if (empty($data['registration_pin'])) {
                    abort(422, 'Enter a 6-digit Cloud API security PIN to register this phone number.');
                }
                Http::withToken($accessToken)->acceptJson()->timeout(20)->post($base . '/' . $data['phone_number_id'] . '/register', [
                    'messaging_product' => 'whatsapp',
                    'pin' => $data['registration_pin'],
                ])->throw();
            }

            $subscription = Http::withToken($accessToken)->acceptJson()->timeout(20)
                ->post($base . '/' . $data['waba_id'] . '/subscribed_apps')->throw()->json();
            if (($subscription['success'] ?? false) !== true) {
                throw new RuntimeException('Meta did not confirm webhook subscription.');
            }

            $apps = Http::withToken($accessToken)->acceptJson()->timeout(20)
                ->get($base . '/' . $data['waba_id'] . '/subscribed_apps')->throw()->json('data', []);
            $appId = (string) config('whatsapp.app_id');
            $subscribed = collect($apps)->contains(fn ($app) =>
                (string) data_get($app, 'whatsapp_business_api_data.id', data_get($app, 'id')) === $appId
            );
            if (! $subscribed) {
                throw new RuntimeException('The app subscription could not be verified with Meta.');
            }

            $tenant = Tenant::find($tenantId);
            $expiresAt = isset($tokenResponse['expires_in'])
                ? now()->addSeconds((int) $tokenResponse['expires_in']) : null;
            $now = now();
            $row = [
                'tenant_id' => $tenantId,
                'waba_id' => $data['waba_id'],
                'phone_number_id' => $data['phone_number_id'],
                'phone_number' => $phone['display_phone_number'] ?? null,
                'access_token' => Crypt::encryptString($accessToken),
                'token_expires_at' => $expiresAt,
                'connection_type' => $connectionType,
                'connection_status' => 'connected',
                'is_webhook_subscribed' => true,
                'appointment_duration_minutes' => 30,
                'opening_time' => '09:00:00',
                'closing_time' => '18:00:00',
                'enabled' => false,
                'connected_at' => $now,
                'updated_at' => $now,
            ];
            $existing = DB::connection('central')->table('business_whatsapp_settings')
                ->where('tenant_id', $tenantId)->first();
            if ($existing) {
                unset($row['appointment_duration_minutes'], $row['opening_time'], $row['closing_time']);
                DB::connection('central')->table('business_whatsapp_settings')->where('id', $existing->id)->update($row);
            } else {
                $row['id'] = (string) Str::uuid();
                $row['created_at'] = $now;
                DB::connection('central')->table('business_whatsapp_settings')->insert($row);
            }

            return ['data' => [
                'connected' => true,
                'phone_number' => $phone['display_phone_number'] ?? null,
                'connection_type' => $connectionType,
                'connected_at' => $now->toIso8601String(),
                'tenant_name' => $tenant?->name,
            ]];
        } catch (Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $exception;
            }
            Log::warning('WhatsApp Embedded Signup failed.', [
                'tenant_id' => $tenantId,
                'waba_id' => $data['waba_id'],
                'phone_number_id' => $data['phone_number_id'],
                'exception' => $exception->getMessage(),
            ]);
            abort(422, 'Meta could not finish connecting this WhatsApp account. Check its permissions and try again.');
        }
    }

    private function connectConfiguredAccount(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $tenant = Tenant::find($tenantId);
        $configuredSlug = (string) config('whatsapp.single_tenant_slug');
        abort_unless($tenant && $configuredSlug !== '' && hash_equals($configuredSlug, (string) $tenant->slug), 403,
            'The configured WhatsApp number is not assigned to this salon.');
        abort_unless($this->config()['data']['ready'], 503,
            'The business-owned WhatsApp Cloud API settings are incomplete.');

        $wabaId = (string) config('whatsapp.waba_id');
        $phoneNumberId = (string) config('whatsapp.phone_number_id');
        $accessToken = (string) config('whatsapp.access_token');
        abort_unless(preg_match('/^\d{5,40}$/', $wabaId) && preg_match('/^\d{5,40}$/', $phoneNumberId), 503,
            'The configured WhatsApp account and phone number IDs are invalid.');

        $base = 'https://graph.facebook.com/' . config('whatsapp.graph_api_version', 'v27.0');
        try {
            $phone = $this->findPhone($base, $accessToken, $wabaId, $phoneNumberId);
            if (! $phone) {
                abort(422, 'The configured phone number does not belong to the configured WhatsApp account.');
            }
            if (($phone['platform_type'] ?? null) !== 'CLOUD_API') {
                abort(422, 'Register this phone number for WhatsApp Cloud API in Meta before connecting it.');
            }

            $subscription = Http::withToken($accessToken)->acceptJson()->timeout(20)
                ->post($base . '/' . $wabaId . '/subscribed_apps')->throw()->json();
            if (($subscription['success'] ?? false) !== true) {
                throw new RuntimeException('Meta did not confirm webhook subscription.');
            }

            $apps = Http::withToken($accessToken)->acceptJson()->timeout(20)
                ->get($base . '/' . $wabaId . '/subscribed_apps')->throw()->json('data', []);
            $appId = (string) config('whatsapp.app_id');
            $subscribed = collect($apps)->contains(fn ($app) =>
                (string) data_get($app, 'whatsapp_business_api_data.id', data_get($app, 'id')) === $appId
            );
            if (! $subscribed) {
                throw new RuntimeException('The app subscription could not be verified with Meta.');
            }

            $now = now();
            $row = [
                'tenant_id' => $tenantId,
                'waba_id' => $wabaId,
                'phone_number_id' => $phoneNumberId,
                'phone_number' => $phone['display_phone_number'] ?? null,
                'access_token' => Crypt::encryptString($accessToken),
                'token_expires_at' => null,
                'connection_type' => 'cloud_api',
                'connection_status' => 'connected',
                'is_webhook_subscribed' => true,
                'enabled' => false,
                'connected_at' => $now,
                'updated_at' => $now,
            ];
            $existing = DB::connection('central')->table('business_whatsapp_settings')
                ->where('tenant_id', $tenantId)->first();
            if ($existing) {
                DB::connection('central')->table('business_whatsapp_settings')
                    ->where('id', $existing->id)->update($row);
            } else {
                $row += [
                    'id' => (string) Str::uuid(),
                    'appointment_duration_minutes' => 30,
                    'opening_time' => '09:00:00',
                    'closing_time' => '18:00:00',
                    'created_at' => $now,
                ];
                DB::connection('central')->table('business_whatsapp_settings')->insert($row);
            }

            return ['data' => [
                'connected' => true,
                'phone_number' => $phone['display_phone_number'] ?? null,
                'connection_type' => 'cloud_api',
                'connected_at' => $now->toIso8601String(),
                'tenant_name' => $tenant->name,
            ]];
        } catch (Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $exception;
            }
            Log::warning('Configured WhatsApp Cloud API connection failed.', [
                'tenant_id' => $tenantId,
                'waba_id' => $wabaId,
                'phone_number_id' => $phoneNumberId,
                'exception' => $exception->getMessage(),
            ]);
            abort(422, 'Meta could not connect the configured WhatsApp number. Check the token, permissions, and number registration.');
        }
    }

    public function disconnect(): array
    {
        $tenantId = app(TenantContext::class)->id();
        if (config('whatsapp.mode') === 'shared') {
            DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->update([
                'enabled' => false,
                'updated_at' => now(),
            ]);

            return ['data' => ['disconnected' => true, 'shared_number_unchanged' => true]];
        }
        DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $tenantId)->update([
            'enabled' => false,
            'connection_status' => 'disconnected',
            'access_token' => '',
            'updated_at' => now(),
        ]);

        return ['data' => ['disconnected' => true]];
    }

    public function status(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $settings = DB::connection('central')->table('business_whatsapp_settings')
            ->where('tenant_id', $tenantId)->first();

        if (config('whatsapp.mode') === 'shared') {
            $connected = filled(config('whatsapp.shared_number'))
                && filled(config('whatsapp.phone_number_id'))
                && filled(config('whatsapp.waba_id'))
                && filled(config('whatsapp.access_token'))
                && $settings?->connection_status === 'connected';

            return ['data' => [
                'connected' => (bool) $connected,
                'connection_status' => $connected ? 'connected' : 'disconnected',
                'connection_type' => 'shared_platform',
                'phone_number' => $settings?->phone_number,
                'phone_number_id' => config('whatsapp.phone_number_id'),
                'webhook_subscribed' => (bool) ($settings?->is_webhook_subscribed ?? false),
                'token_expires_at' => null,
                'connected_at' => $settings?->connected_at,
            ]];
        }

        return ['data' => [
            'connected' => $this->currentStatus($settings) === 'connected' && filled($settings?->access_token),
            'connection_status' => $this->currentStatus($settings),
            'connection_type' => $settings?->connection_type,
            'phone_number' => $settings?->phone_number,
            'phone_number_id' => $settings?->phone_number_id,
            'webhook_subscribed' => (bool) ($settings?->is_webhook_subscribed ?? false),
            'token_expires_at' => $settings?->token_expires_at,
            'connected_at' => $settings?->connected_at,
            'last_webhook_received_at' => $settings?->last_webhook_received_at,
        ]];
    }

    private function findPhone(string $base, string $token, string $wabaId, string $phoneNumberId): ?array
    {
        $url = $base . '/' . $wabaId . '/phone_numbers';
        do {
            $response = Http::withToken($token)->acceptJson()->timeout(20)->get($url, [
                'fields' => 'id,display_phone_number,verified_name,is_on_biz_app,platform_type',
            ])->throw()->json();
            foreach (($response['data'] ?? []) as $phone) {
                if ((string) ($phone['id'] ?? '') === $phoneNumberId) {
                    return $phone;
                }
            }
            $url = $response['paging']['next'] ?? null;
        } while ($url);

        return null;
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
