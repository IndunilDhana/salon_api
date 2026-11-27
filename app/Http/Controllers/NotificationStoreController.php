<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationStoreController extends Controller
{
    private function verifyStoreToken(Request $request): void
    {
        $token = config('notifications.store_token');
        abort_unless(is_string($token) && strlen($token) >= 32
            && hash_equals($token, (string) $request->header('X-Notification-Store-Token')), 403);
    }

    public function recipients(Request $request): JsonResponse
    {
        $this->verifyStoreToken($request);
        $data = $request->validate([
            'tenant' => ['required', 'string', 'max:64'],
            'owners_only' => ['sometimes', 'boolean'],
        ]);

        $members = DB::connection('central')->table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('tenants.slug', $data['tenant']);
        if ($data['owners_only'] ?? false) {
            $members->join('tenant_roles', function ($join) {
                $join->on('tenant_roles.id', '=', 'memberships.role_id')
                    ->on('tenant_roles.tenant_id', '=', 'memberships.tenant_id');
            })->where('tenant_roles.is_owner', true);
        }

        return response()->json(['data' => $members->pluck('memberships.user_id')])
            ->header('Cache-Control', 'no-store');
    }

    public function __invoke(Request $request, string $collection): JsonResponse
    {
        $this->verifyStoreToken($request);

        $db = DB::connection('central');
        $records = $db->table('notification_records')->where('collection', $collection);
        if ($request->isMethod('GET')) {
            $query = $records->orderByDesc('updated_at')->orderBy('record_key');
            if ($collection === 'broadcasts') {
                $query->limit(100);
            }

            return response()->json(['data' => $query->get()->map(fn ($row) => json_decode($row->value, true, 512, JSON_THROW_ON_ERROR))])
                ->header('Cache-Control', 'no-store');
        }

        $rules = ['key' => ['required', 'string', 'max:191']];
        if ($request->isMethod('DELETE')) {
            abort_unless($collection === 'subscriptions', 405);
            $data = $request->validate([...$rules, 'endpoint' => ['nullable', 'string', 'max:4096']]);
            $db->transaction(function () use ($records, $data) {
                $row = (clone $records)->where('record_key', $data['key'])->lockForUpdate()->first();
                if (!$row) {
                    return;
                }
                $value = json_decode($row->value, true, 512, JSON_THROW_ON_ERROR);
                // An expired send must not delete an endpoint renewed meanwhile.
                if (isset($data['endpoint']) && ($value['subscription']['endpoint'] ?? null) !== $data['endpoint']) {
                    return;
                }
                (clone $records)->where('record_key', $data['key'])->delete();
            });

            return response()->json(['data' => null]);
        }

        $data = $request->validate([...$rules, 'value' => ['required', 'array'], 'insertOnly' => ['sometimes', 'boolean']]);
        if ($collection === 'subscriptions') {
            $request->validate([
                'value.deviceId' => ['required', 'string', 'same:key'],
                'value.subscription.endpoint' => ['required', 'url:https', 'max:4096'],
                'value.subscription.keys.auth' => ['required', 'string'],
                'value.subscription.keys.p256dh' => ['required', 'string'],
            ]);
        }
        $now = now();
        $record = [
            'collection' => $collection,
            'record_key' => $data['key'],
            'value' => json_encode($data['value'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($data['insertOnly'] ?? false) {
            $db->table('notification_records')->insertOrIgnore($record);
        } else {
            $db->table('notification_records')->upsert([$record], ['collection', 'record_key'], ['value', 'updated_at']);
        }

        return response()->json(['data' => $data['value']]);
    }
}
