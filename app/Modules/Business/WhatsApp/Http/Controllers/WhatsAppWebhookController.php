<?php

namespace App\Modules\Business\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Modules\Shared\Subscriptions\Contracts\SubscriptionReaderInterface;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $expectedToken = (string) config('whatsapp.webhook_verify_token');
        $providedToken = (string) $request->query('hub_verify_token');
        if ($expectedToken === '' || ! hash_equals($expectedToken, $providedToken) || $request->query('hub_mode') !== 'subscribe') {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request)
    {
        $appSecret = (string) config('whatsapp.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        $expectedSignature = $appSecret !== '' ? 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret) : '';
        if ($expectedSignature === '' || $signature === '' || ! hash_equals($expectedSignature, $signature)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        DB::connection('central')->table('whatsapp_booking_conversations')->where('expires_at', '<', now())->delete();
        DB::connection('central')->table('whatsapp_booking_webhook_events')->where('processed_at', '<', now()->subDays(30))->delete();
        $payload = $request->json()->all();
        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $phoneNumberId = (string) data_get($value, 'metadata.phone_number_id', '');
                if ($phoneNumberId === '') {
                    if (($change['field'] ?? '') === 'account_update') {
                        $wabaId = (string) data_get($value, 'waba_info.waba_id', '');
                        if ($wabaId !== '') {
                            $accountSettings = DB::connection('central')->table('business_whatsapp_settings')->where('waba_id', $wabaId);
                            $accountSettings->update(['last_webhook_received_at' => now(), 'updated_at' => now()]);
                            if (data_get($value, 'event') === 'PARTNER_REMOVED') {
                                $accountSettings->update(['enabled' => false, 'connection_status' => 'reauthorization_required', 'is_webhook_subscribed' => false, 'updated_at' => now()]);
                            }
                        }
                    }
                    continue;
                }
                if (config('whatsapp.mode') === 'shared') {
                    if ($phoneNumberId !== (string) config('whatsapp.phone_number_id')) {
                        continue;
                    }
                    foreach (($value['messages'] ?? []) as $message) {
                        try {
                            $this->handleSharedMessage($message, $value, $phoneNumberId);
                        } catch (Throwable $exception) {
                            Log::error('Shared WhatsApp appointment message failed.', [
                                'message_id' => $message['id'] ?? null,
                                'exception' => $exception->getMessage(),
                            ]);
                        }
                    }
                    continue;
                }
                $settings = DB::connection('central')->table('business_whatsapp_settings')
                    ->where('phone_number_id', $phoneNumberId)->first();
                if (! $settings) {
                    continue;
                }
                DB::connection('central')->table('business_whatsapp_settings')->where('id', $settings->id)->update([
                    'last_webhook_received_at' => now(),
                    'updated_at' => now(),
                ]);
                if ($settings->token_expires_at && now()->greaterThanOrEqualTo($settings->token_expires_at)) {
                    DB::connection('central')->table('business_whatsapp_settings')->where('id', $settings->id)->update([
                        'enabled' => false,
                        'connection_status' => 'reauthorization_required',
                        'updated_at' => now(),
                    ]);
                    continue;
                }
                if (! $settings->enabled || ($settings->connection_status ?? 'connected') !== 'connected') {
                    continue;
                }
                foreach (($value['messages'] ?? []) as $message) {
                    try {
                        $this->handleMessage($message, $value, $settings);
                    } catch (Throwable $exception) {
                        Log::error('WhatsApp appointment message failed.', [
                            'tenant_id' => $settings->tenant_id,
                            'message_id' => $message['id'] ?? null,
                            'exception' => $exception->getMessage(),
                        ]);
                    }
                }
            }
        }

        return response()->json(['received' => true]);
    }

    private function handleMessage(array $message, array $value, object $settings, bool $eventAlreadyClaimed = false): void
    {
        $messageId = (string) ($message['id'] ?? '');
        $customerWaId = (string) ($message['from'] ?? '');
        if ($messageId === '' || $customerWaId === '') {
            return;
        }
        if (! $eventAlreadyClaimed) {
            $inserted = DB::connection('central')->table('whatsapp_booking_webhook_events')->insertOrIgnore([
                'message_id' => $messageId,
                'processed_at' => now(),
            ]);
            if (! $inserted) {
                return;
            }
        }

        $text = trim((string) (
            data_get($message, 'text.body')
            ?? data_get($message, 'interactive.button_reply.title')
            ?? data_get($message, 'interactive.list_reply.title')
            ?? ''
        ));
        if ($text === '') {
            $this->sendText($settings, $customerWaId, 'Please send a text reply to continue booking. වෙන්කිරීම කරගෙන යාමට පණිවිඩයක් යවන්න.');
            return;
        }
        if (in_array(Str::lower($text), ['cancel', 'stop'], true)) {
            DB::connection('central')->table('whatsapp_booking_conversations')
                ->where('phone_number_id', $settings->phone_number_id)->where('customer_wa_id', $customerWaId)->delete();
            $this->sendText($settings, $customerWaId, 'Booking cancelled. Send BOOK any time to start again. වෙන්කිරීම අවලංගු කළා. නැවත ආරම්භ කිරීමට BOOK යවන්න.');
            return;
        }

        $conversations = DB::connection('central')->table('whatsapp_booking_conversations');
        $conversation = $conversations->where('phone_number_id', $settings->phone_number_id)
            ->where('customer_wa_id', $customerWaId)->first();
        if ($conversation && in_array(Str::lower($text), ['book', 'start', 'restart'], true)) {
            $conversations->where('id', $conversation->id)->delete();
            $conversation = null;
        }
        if ($conversation && CarbonImmutable::parse($conversation->expires_at)->isPast()) {
            $conversations->where('id', $conversation->id)->delete();
            $conversation = null;
        }

        $tenant = Tenant::find($settings->tenant_id);
        if (! $tenant || $tenant->status !== 'active') {
            $this->sendText($settings, $customerWaId, 'This salon is not accepting WhatsApp bookings right now. Please contact the salon directly.');
            return;
        }
        $summary = app(SubscriptionReaderInterface::class)->summary($tenant->subscription);
        if (! $summary || ! $summary['access_allowed'] || ! in_array('appointments', $summary['features'], true)) {
            $this->sendText($settings, $customerWaId, 'Online appointments are temporarily unavailable. Please contact the salon directly.');
            return;
        }

        $booking = $conversation && $conversation->booking_data ? json_decode($conversation->booking_data, true) : [];
        $step = $conversation?->step ?? 'start';
        $profileName = (string) (data_get($value, 'contacts.0.profile.name') ?: 'WhatsApp customer');

        if ($step === 'start') {
            $booking = ['customer_name' => mb_substr($profileName, 0, 100)];
            $this->saveConversation($settings, $customerWaId, 'language', $booking);
            $this->sendText($settings, $customerWaId, "Welcome to {$tenant->name}! Choose a language / භාෂාව තෝරන්න:\n1. English\n2. සිංහල");
            return;
        }

        if ($step === 'language') {
            if (! in_array($text, ['1', '2'], true)) {
                $this->sendText($settings, $customerWaId, 'Reply 1 for English or 2 for Sinhala. ඉංග්‍රීසි සඳහා 1 හෝ සිංහල සඳහා 2 යවන්න.');
                return;
            }
            $booking['language'] = $text === '2' ? 'si' : 'en';
            $services = DB::connection('tenant')->table('catalog_items')->where('tenant_id', $tenant->id)
                ->where('type', 'service')->where('active', true)->orderBy('name')->limit(9)->get(['id', 'name', 'price_minor']);
            if ($services->isEmpty()) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'This salon has no active services available to book yet.', 'මෙම සැලෝනයේ වෙන්කරගත හැකි සක්‍රීය සේවා දැනට නැත.'));
                return;
            }
            $booking['services'] = $services->map(fn ($service) => [
                'id' => $service->id, 'name' => $service->name, 'price_minor' => (int) $service->price_minor,
            ])->all();
            $this->saveConversation($settings, $customerWaId, 'service', $booking);
            $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Choose a service by replying with its number:\n', 'අංකය යවමින් සේවාව තෝරන්න:\n') . $this->numbered($services->pluck('name')->all()) . "\n" . $this->languageText($booking, 'Reply CANCEL to stop.', 'අවලංගු කිරීමට CANCEL යවන්න.'));
            return;
        }

        if ($step === 'service') {
            $services = $booking['services'] ?? [];
            $index = $this->choiceIndex($text, count($services));
            if ($index === null) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Reply with one of the service numbers shown, or CANCEL.', 'පෙන්වා ඇති සේවා අංකයකට හෝ CANCEL යවන්න.'));
                return;
            }
            $booking['service'] = $services[$index];
            $branchLimit = max(1, (int) ($summary['included_branches'] ?? 1) + (int) ($summary['paid_additional_branches'] ?? 0));
            $branches = DB::connection('tenant')->table('branches')->where('tenant_id', $tenant->id)->where('active', true)->orderByDesc('is_main')->orderBy('created_at')->limit($branchLimit)->get(['id', 'name']);
            if ($branches->isEmpty()) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'This salon has no active branch available for booking.', 'මෙම සැලෝනයේ වෙන්කරගත හැකි සක්‍රීය ශාඛාවක් නැත.'));
                return;
            }
            $booking['branches'] = $branches->map(fn ($branch) => ['id' => $branch->id, 'name' => $branch->name])->all();
            if ($branches->count() === 1) {
                $booking['branch'] = $booking['branches'][0];
                $this->saveConversation($settings, $customerWaId, 'date', $booking);
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'What date would you like? Reply YYYY-MM-DD (for example 2026-12-01).', 'ඔබට අවශ්‍ය දිනය YYYY-MM-DD ලෙස යවන්න (උදා: 2026-12-01).'));
            } else {
                $this->saveConversation($settings, $customerWaId, 'branch', $booking);
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Choose a branch by replying with its number:\n', 'අංකය යවා ශාඛාව තෝරන්න:\n') . $this->numbered($branches->pluck('name')->all()));
            }
            return;
        }

        if ($step === 'branch') {
            $branches = $booking['branches'] ?? [];
            $index = $this->choiceIndex($text, count($branches));
            if ($index === null) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Reply with one of the branch numbers shown.', 'පෙන්වා ඇති ශාඛා අංකයකට පිළිතුරු දෙන්න.'));
                return;
            }
            $booking['branch'] = $branches[$index];
            $this->saveConversation($settings, $customerWaId, 'date', $booking);
            $this->sendText($settings, $customerWaId, $this->languageText($booking, 'What date would you like? Reply YYYY-MM-DD (for example 2026-12-01).', 'ඔබට අවශ්‍ය දිනය YYYY-MM-DD ලෙස යවන්න (උදා: 2026-12-01).'));
            return;
        }

        if ($step === 'date') {
            $date = $this->parseDate($text, $tenant->timezone);
            if (! $date || $date->startOfDay()->lt(CarbonImmutable::now($tenant->timezone)->startOfDay())) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Please enter a valid date from today onward using YYYY-MM-DD.', 'අද හෝ ඉදිරි දිනයක් YYYY-MM-DD ආකාරයෙන් ඇතුළත් කරන්න.'));
                return;
            }
            $booking['date'] = $date->format('Y-m-d');
            $this->saveConversation($settings, $customerWaId, 'time', $booking);
            $opening = substr((string) ($settings->opening_time ?? '09:00:00'), 0, 5);
            $closing = substr((string) ($settings->closing_time ?? '18:00:00'), 0, 5);
            $this->sendText($settings, $customerWaId, $this->languageText($booking, "What start time works for you? Salon hours are {$opening}–{$closing}. Reply in 24-hour format, for example 14:30.", "ඔබට සුදුසු ආරම්භක වේලාව යවන්න. සැලෝනය විවෘත වේලාව {$opening}–{$closing} යි. 24-පැය ආකාරයෙන් යවන්න (උදා: 14:30)."));
            return;
        }

        if ($step === 'time') {
            $time = $this->parseTime($text);
            $start = $time ? $this->localStart($booking['date'] ?? '', $time, $tenant->timezone) : null;
            if (! $start || $start->lte(CarbonImmutable::now($tenant->timezone))) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Please enter a future start time in 24-hour format, for example 14:30.', 'ඉදිරි වේලාවක් 24-පැය ආකාරයෙන් ඇතුළත් කරන්න (උදා: 14:30).'));
                return;
            }
            $opening = substr((string) ($settings->opening_time ?? '09:00:00'), 0, 5);
            $closing = substr((string) ($settings->closing_time ?? '18:00:00'), 0, 5);
            $businessOpen = $this->localStart($booking['date'], $opening, $tenant->timezone);
            $businessClose = $this->localStart($booking['date'], $closing, $tenant->timezone);
            $appointmentEnd = $start->addMinutes((int) $settings->appointment_duration_minutes);
            if (! $businessOpen || ! $businessClose || $start->lt($businessOpen) || $appointmentEnd->gt($businessClose)) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, "Please choose a time within salon hours {$opening}–{$closing} that allows the full appointment duration.", "සම්පූර්ණ වෙන්කිරීමේ කාලය සඳහා සැලෝනයේ වේලාවන් වන {$opening}–{$closing} ඇතුළත වේලාවක් තෝරන්න."));
                return;
            }
            $booking['time'] = $time;
            $branchId = $booking['branch']['id'] ?? null;
            $staff = DB::connection('tenant')->table('staff')->where('tenant_id', $tenant->id)->where('active', true)
                ->where(function ($query) use ($branchId) { $query->where('branch_id', $branchId)->orWhereNull('branch_id'); })
                ->orderBy('name')->limit(9)->get(['id', 'name']);
            if ($staff->isEmpty()) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'No active team members are available at this branch right now.', 'මෙම ශාඛාවේ සක්‍රීය කාර්ය මණ්ඩල සාමාජිකයන් දැනට නැත.'));
                return;
            }
            $booking['staff_choices'] = $staff->map(fn ($member) => ['id' => $member->id, 'name' => $member->name])->all();
            $staffNames = $staff->pluck('name')->all();
            $this->saveConversation($settings, $customerWaId, 'staff', $booking);
            $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Choose a team member by number, or reply 0 for any available:', 'අංකයෙන් කාර්ය මණ්ඩල සාමාජිකයෙකු තෝරන්න, ඕනෑම අයෙකු සඳහා 0 යවන්න:') . "\n0. " . $this->languageText($booking, 'Any available team member', 'ඕනෑම ලබාගත හැකි සාමාජිකයෙකු') . "\n" . $this->numbered($staffNames));
            return;
        }

        if ($step === 'staff') {
            $choices = $booking['staff_choices'] ?? [];
            $index = filter_var($text, FILTER_VALIDATE_INT);
            if ($index === false || $index < 0 || $index > count($choices)) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Reply with a team member number, or 0 for any available member.', 'කාර්ය මණ්ඩල අංකයකට හෝ ඕනෑම අයෙකු සඳහා 0 යවන්න.'));
                return;
            }
            $booking['staff_id'] = $index === 0 ? null : ($choices[$index - 1]['id'] ?? null);
            $booking['staff_name'] = $index === 0 ? 'Any available team member' : ($choices[$index - 1]['name'] ?? '');
            $this->saveConversation($settings, $customerWaId, 'confirm', $booking);
            $currency = $tenant->currency;
            $price = number_format(((int) ($booking['service']['price_minor'] ?? 0)) / 100, 2);
            $details = $booking['language'] === 'si'
                ? "ඔබගේ වෙන්කිරීම තහවුරු කරන්න:\nසේවාව: {$booking['service']['name']}\nශාඛාව: {$booking['branch']['name']}\nදිනය: {$booking['date']} වේලාව {$booking['time']}\nකාර්ය මණ්ඩලය: {$booking['staff_name']}\nමිල: {$currency} {$price}\n\nවෙන්කිරීමට ඔව් යවන්න, අවලංගු කිරීමට CANCEL යවන්න."
                : "Please confirm your appointment:\nService: {$booking['service']['name']}\nBranch: {$booking['branch']['name']}\nDate: {$booking['date']} at {$booking['time']}\nTeam member: {$booking['staff_name']}\nPrice: {$currency} {$price}\n\nReply YES to book or CANCEL to stop.";
            $this->sendText($settings, $customerWaId, $details);
            return;
        }

        if ($step === 'confirm') {
            if (! in_array(Str::lower($text), ['yes', 'y', 'confirm', '1', 'ඔව්'], true)) {
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'Reply YES to confirm this appointment, or CANCEL to stop.', 'වෙන්කිරීම තහවුරු කිරීමට ඔව් යවන්න, නැතහොත් CANCEL යවන්න.'));
                return;
            }
            $result = $this->createAppointment($tenant, $settings, $booking);
            if (! $result) {
                $this->saveConversation($settings, $customerWaId, 'time', $booking);
                $this->sendText($settings, $customerWaId, $this->languageText($booking, 'That time was just taken. Please send another future time in 24-hour format, such as 15:00.', 'එම වේලාව දැන් වෙන්වී ඇත. වෙනත් ඉදිරි වේලාවක් 24-පැය ආකාරයෙන් යවන්න (උදා: 15:00).'));
                return;
            }
            DB::connection('central')->table('whatsapp_booking_conversations')
                ->where('phone_number_id', $settings->phone_number_id)->where('customer_wa_id', $customerWaId)->delete();
            $confirmation = $booking['language'] === 'si'
                ? "ඔබගේ වෙන්කිරීම සාර්ථකයි!\nවෙන්කිරීමේ අංකය: {$result['id']}\nසේවාව: {$booking['service']['name']}\nදිනය: {$booking['date']} වේලාව {$booking['time']}\nඔබව හමුවීමට බලාපොරොත්තු වෙමු."
                : "Your appointment is booked!\nBooking reference: {$result['id']}\nService: {$booking['service']['name']}\nDate: {$booking['date']} at {$booking['time']}\nWe look forward to seeing you.";
            $this->sendText($settings, $customerWaId, $confirmation);
            return;
        }

        DB::connection('central')->table('whatsapp_booking_conversations')
            ->where('phone_number_id', $settings->phone_number_id)->where('customer_wa_id', $customerWaId)->delete();
        $this->sendText($settings, $customerWaId, 'Let’s start again. Send BOOK to make an appointment. නැවත ආරම්භ කිරීමට BOOK යවන්න.');
    }

    private function handleSharedMessage(array $message, array $value, string $phoneNumberId): void
    {
        $messageId = (string) ($message['id'] ?? '');
        $customerWaId = (string) ($message['from'] ?? '');
        if ($messageId === '' || $customerWaId === '') {
            return;
        }
        $inserted = DB::connection('central')->table('whatsapp_booking_webhook_events')->insertOrIgnore([
            'message_id' => $messageId,
            'processed_at' => now(),
        ]);
        if (! $inserted) {
            return;
        }

        $settingsTable = DB::connection('central')->table('business_whatsapp_settings');
        $messageText = trim((string) (
            data_get($message, 'text.body')
            ?? data_get($message, 'interactive.button_reply.title')
            ?? data_get($message, 'interactive.list_reply.title')
            ?? ''
        ));
        $profileName = (string) (data_get($value, 'contacts.0.profile.name') ?: 'WhatsApp customer');
        $transport = (object) [
            'tenant_id' => null,
            'phone_number_id' => $phoneNumberId,
            'access_token' => null,
            'appointment_duration_minutes' => 30,
            'opening_time' => '09:00:00',
            'closing_time' => '18:00:00',
        ];

        if ($messageText === '') {
            $this->sendText($transport, $customerWaId, 'Please send a text message. To book, open your salon\'s WhatsApp link or send its Shop Code (for example, SLN-1042).');
            return;
        }

        if (preg_match('/^(?:SHOP\s*CODE\s*[:\-]?\s*)?(SLN-[A-Z0-9]{4,12})$/i', $messageText, $matches)) {
            $shopCode = strtoupper($matches[1]);
            $salonSettings = $settingsTable->where('shop_code', $shopCode)->first();
            if (! $salonSettings) {
                $this->sendText($transport, $customerWaId, 'That Shop Code was not found. Check the code from the salon and send it again.');
                return;
            }

            $this->selectSalon($phoneNumberId, $customerWaId, $salonSettings, $shopCode);
            $settings = $this->sharedTransportSettings($salonSettings, $phoneNumberId);
            $tenant = Tenant::find($salonSettings->tenant_id);
            if (! $salonSettings->enabled || ! $tenant || $tenant->status !== 'active') {
                $this->sendText($settings, $customerWaId, 'This salon is not accepting WhatsApp bookings right now. Please contact the salon directly.');
                return;
            }
            $summary = app(SubscriptionReaderInterface::class)->summary($tenant->subscription);
            if (! $summary || ! $summary['access_allowed'] || ! in_array('appointments', $summary['features'], true)) {
                $this->sendText($settings, $customerWaId, 'Online appointments are temporarily unavailable. Please contact the salon directly.');
                return;
            }

            $this->startSharedBooking($settings, $customerWaId, $profileName, $tenant->name);
            return;
        }

        $context = DB::connection('central')->table('whatsapp_booking_customer_contexts')
            ->where('phone_number_id', $phoneNumberId)->where('customer_wa_id', $customerWaId)->first();
        $activeTenantId = $context?->active_tenant_id;
        $salonSettings = $activeTenantId
            ? $settingsTable->where('tenant_id', $activeTenantId)->first()
            : null;
        if (! $context || ! $salonSettings) {
            $this->sendText($transport, $customerWaId, 'Welcome! To book an appointment, open your salon\'s WhatsApp link or send its Shop Code (for example, SLN-1042).');
            return;
        }

        $settings = $this->sharedTransportSettings($salonSettings, $phoneNumberId);
        $activeTenant = Tenant::find($activeTenantId);
        if (! $activeTenant) {
            DB::connection('central')->table('whatsapp_booking_customer_contexts')->where('id', $context->id)->delete();
            $this->sendText($transport, $customerWaId, 'That salon is no longer available. Send a valid Shop Code to choose another salon.');
            return;
        }
        DB::connection('central')->table('business_whatsapp_settings')->where('tenant_id', $activeTenantId)->update([
            'last_webhook_received_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = DB::connection('central')->table('whatsapp_booking_conversations')
            ->where('phone_number_id', $phoneNumberId)->where('customer_wa_id', $customerWaId)->first();
        if ($conversation && CarbonImmutable::parse($conversation->expires_at)->isPast()) {
            DB::connection('central')->table('whatsapp_booking_conversations')->where('id', $conversation->id)->delete();
            $conversation = null;
        }

        if (! $salonSettings->enabled || $activeTenant->status !== 'active') {
            if ($conversation) {
                DB::connection('central')->table('whatsapp_booking_conversations')->where('id', $conversation->id)->delete();
            }
            $this->sendText($settings, $customerWaId, 'This salon is not accepting WhatsApp bookings right now. Send a new Shop Code to switch salons.');
            return;
        }

        if ($conversation?->step === 'salon_confirm') {
            if (in_array(Str::lower($messageText), ['1', 'yes', 'y'], true)) {
                DB::connection('central')->table('whatsapp_booking_conversations')->where('id', $conversation->id)->delete();
                $this->startSharedBooking($settings, $customerWaId, $profileName, $activeTenant->name);
                return;
            }
            if (in_array(Str::lower($messageText), ['cancel', 'stop', 'no', '2'], true)) {
                DB::connection('central')->table('whatsapp_booking_conversations')->where('id', $conversation->id)->delete();
                $this->sendText($settings, $customerWaId, 'Okay. Send a new Shop Code whenever you want to book with a different salon.');
                return;
            }
            $this->sendText($settings, $customerWaId, "Welcome back! Do you want to book with {$activeTenant?->name} again? Reply 1 for Yes, or send a new Shop Code to switch salons.");
            return;
        }

        if ($conversation) {
            $this->handleMessage($message, $value, $settings, true);
            return;
        }

        $this->saveConversation($settings, $customerWaId, 'salon_confirm', ['customer_name' => $profileName]);
        $this->sendText($settings, $customerWaId, "Welcome back! Do you want to book with {$activeTenant->name} again? Reply 1 for Yes, or send a new Shop Code to switch salons.");
    }

    private function selectSalon(string $phoneNumberId, string $customerWaId, object $salonSettings, string $shopCode): void
    {
        DB::connection('central')->transaction(function () use ($phoneNumberId, $customerWaId, $salonSettings, $shopCode) {
            $contexts = DB::connection('central')->table('whatsapp_booking_customer_contexts');
            $context = $contexts->where('phone_number_id', $phoneNumberId)
                ->where('customer_wa_id', $customerWaId)->lockForUpdate()->first();
            $fromTenantId = $context?->active_tenant_id;
            $toTenantId = (string) $salonSettings->tenant_id;
            $action = $fromTenantId && (string) $fromTenantId !== $toTenantId ? 'switched' : 'selected';
            DB::connection('central')->table('whatsapp_booking_salon_switch_history')->insert([
                'id' => (string) Str::uuid(),
                'phone_number_id' => $phoneNumberId,
                'customer_wa_id' => $customerWaId,
                'from_tenant_id' => $fromTenantId,
                'to_tenant_id' => $toTenantId,
                'shop_code' => $shopCode,
                'action' => $action,
                'created_at' => now(),
            ]);
            $contextValues = [
                'active_tenant_id' => $toTenantId,
                'last_interacted_at' => now(),
                'updated_at' => now(),
            ];
            if ($context) {
                $contexts->where('id', $context->id)->update($contextValues);
            } else {
                $contexts->insert($contextValues + [
                    'phone_number_id' => $phoneNumberId,
                    'customer_wa_id' => $customerWaId,
                    'created_at' => now(),
                ]);
            }
            DB::connection('central')->table('business_whatsapp_settings')->where('id', $salonSettings->id)->update([
                'last_webhook_received_at' => now(),
                'updated_at' => now(),
            ]);
            DB::connection('central')->table('whatsapp_booking_conversations')
                ->where('phone_number_id', $phoneNumberId)->where('customer_wa_id', $customerWaId)->delete();
        });
    }

    private function sharedTransportSettings(object $salonSettings, string $phoneNumberId): object
    {
        return (object) [
            'tenant_id' => $salonSettings->tenant_id,
            'phone_number_id' => $phoneNumberId,
            'access_token' => null,
            'appointment_duration_minutes' => $salonSettings->appointment_duration_minutes,
            'opening_time' => $salonSettings->opening_time,
            'closing_time' => $salonSettings->closing_time,
            'enabled' => $salonSettings->enabled,
        ];
    }

    private function startSharedBooking(object $settings, string $customerWaId, string $profileName, string $salonName): void
    {
        $booking = ['customer_name' => mb_substr($profileName, 0, 100)];
        $this->saveConversation($settings, $customerWaId, 'language', $booking);
        $this->sendText($settings, $customerWaId, "Welcome to {$salonName}! Choose a language / Sinhala භාෂාව තෝරන්න:\n1. English\n2. Sinhala සිංහල");
    }

    private function createAppointment(Tenant $tenant, object $settings, array $booking): ?array
    {
        $timezone = $tenant->timezone ?: 'UTC';
        $start = $this->localStart((string) $booking['date'], (string) $booking['time'], $timezone);
        if (! $start) {
            return null;
        }
        $duration = max(15, min(240, (int) $settings->appointment_duration_minutes));
        $end = $start->addMinutes($duration)->utc();
        $startUtc = $start->utc();
        $tenantId = $tenant->id;
        $branchId = $booking['branch']['id'];

        return DB::connection('tenant')->transaction(function () use ($tenantId, $branchId, $booking, $startUtc, $end, $settings) {
            $staffQuery = DB::connection('tenant')->table('staff')->where('tenant_id', $tenantId)->where('active', true)
                ->where(function ($query) use ($branchId) { $query->where('branch_id', $branchId)->orWhereNull('branch_id'); });
            if (! empty($booking['staff_id'])) {
                $staffQuery->where('id', $booking['staff_id']);
            }
            $staffList = $staffQuery->orderBy('name')->lockForUpdate()->get(['id', 'name', 'commission_bps']);
            foreach ($staffList as $staff) {
                $overlaps = DB::connection('tenant')->table('appointments')->where('tenant_id', $tenantId)
                    ->where('staff_id', $staff->id)->where('status', '!=', 'cancelled')
                    ->where('starts_at', '<', $end)->where('ends_at', '>', $startUtc)->exists();
                if ($overlaps) {
                    continue;
                }
                $id = (string) Str::uuid();
                $now = now();
                DB::connection('tenant')->table('appointments')->insert([
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'staff_id' => $staff->id,
                    'branch_id' => $branchId,
                    'customer_name' => $booking['customer_name'] ?? 'WhatsApp customer',
                    'service_name' => $booking['service']['name'],
                    'starts_at' => $startUtc,
                    'ends_at' => $end,
                    'price_minor' => (int) $booking['service']['price_minor'],
                    'commission_bps' => (int) $staff->commission_bps,
                    'status' => 'booked',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return ['id' => $id, 'staff_name' => $staff->name];
            }

            return null;
        }, 3);
    }

    private function saveConversation(object $settings, string $customerWaId, string $step, array $booking): void
    {
        $table = DB::connection('central')->table('whatsapp_booking_conversations');
        $existing = $table->where('phone_number_id', $settings->phone_number_id)->where('customer_wa_id', $customerWaId)->first();
        $data = [
            'tenant_id' => $settings->tenant_id,
            'phone_number_id' => $settings->phone_number_id,
            'customer_wa_id' => $customerWaId,
            'step' => $step,
            'booking_data' => json_encode($booking, JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHours(24),
            'updated_at' => now(),
        ];
        if ($existing) {
            $table->where('id', $existing->id)->update($data);
        } else {
            $data['created_at'] = now();
            $table->insert($data);
        }
    }

    private function sendText(object $settings, string $to, string $body): void
    {
        try {
            $token = config('whatsapp.mode') === 'shared'
                ? (string) config('whatsapp.access_token')
                : Crypt::decryptString($settings->access_token);
            $response = Http::withToken($token)->acceptJson()->timeout(12)->post(
                'https://graph.facebook.com/' . config('whatsapp.graph_api_version') . '/' . $settings->phone_number_id . '/messages',
                ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr($body, 0, 4000)]]
            );
            if (! $response->successful()) {
                Log::warning('WhatsApp message send failed.', ['status' => $response->status(), 'response' => $response->json()]);
                if (config('whatsapp.mode') !== 'shared'
                    && ($response->status() === 401 || (int) data_get($response->json(), 'error.code') === 190)) {
                    DB::connection('central')->table('business_whatsapp_settings')
                        ->where('phone_number_id', $settings->phone_number_id)->update([
                            'enabled' => false,
                            'connection_status' => 'reauthorization_required',
                            'updated_at' => now(),
                        ]);
                }
            }
        } catch (Throwable $exception) {
            Log::error('WhatsApp message send exception.', ['exception' => $exception->getMessage()]);
        }
    }

    private function numbered(array $values): string
    {
        $lines = [];
        foreach ($values as $index => $value) {
            $lines[] = ($index + 1) . '. ' . $value;
        }

        return implode("\n", $lines);
    }

    private function languageText(array $booking, string $english, string $sinhala): string
    {
        return ($booking['language'] ?? 'en') === 'si' ? $sinhala : $english;
    }

    private function choiceIndex(string $text, int $count): ?int
    {
        $choice = filter_var($text, FILTER_VALIDATE_INT);
        if ($choice === false || $choice < 1 || $choice > $count) {
            return null;
        }

        return $choice - 1;
    }

    private function parseDate(string $text, string $timezone): ?CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $text, $timezone);

            return $date && $date->format('Y-m-d') === $text ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function parseTime(string $text): ?string
    {
        try {
            $time = CarbonImmutable::createFromFormat('!H:i', $text, 'UTC');

            return $time && $time->format('H:i') === $text ? $text : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function localStart(string $date, string $time, string $timezone): ?CarbonImmutable
    {
        try {
            $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, $timezone);

            return $start && $start->format('Y-m-d H:i') === $date . ' ' . $time ? $start : null;
        } catch (Throwable) {
            return null;
        }
    }
}
