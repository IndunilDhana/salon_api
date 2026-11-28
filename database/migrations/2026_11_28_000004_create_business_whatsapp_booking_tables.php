<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('business_whatsapp_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->unique();
            $table->string('waba_id', 80);
            $table->string('phone_number_id', 80)->unique();
            $table->longText('access_token');
            $table->unsignedSmallInteger('appointment_duration_minutes')->default(30);
            $table->time('opening_time')->default('09:00:00');
            $table->time('closing_time')->default('18:00:00');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::connection('central')->create('whatsapp_booking_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id')->index();
            $table->string('phone_number_id', 80);
            $table->string('customer_wa_id', 40);
            $table->string('step', 24);
            $table->json('booking_data')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['phone_number_id', 'customer_wa_id'], 'wa_booking_conversation_unique');
        });

        Schema::connection('central')->create('whatsapp_booking_webhook_events', function (Blueprint $table) {
            $table->string('message_id', 160)->primary();
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('whatsapp_booking_webhook_events');
        Schema::connection('central')->dropIfExists('whatsapp_booking_conversations');
        Schema::connection('central')->dropIfExists('business_whatsapp_settings');
    }
};
