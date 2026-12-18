<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('business_whatsapp_settings', function (Blueprint $table) {
            $table->dropUnique('business_whatsapp_settings_phone_number_id_unique');
            $table->string('shop_code', 20)->nullable()->unique();
            $table->string('waba_id', 80)->nullable()->change();
            $table->string('phone_number_id', 80)->nullable()->change();
            $table->longText('access_token')->nullable()->change();
        });

        Schema::connection('central')->create('whatsapp_booking_customer_contexts', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number_id', 80);
            $table->string('customer_wa_id', 40);
            $table->uuid('active_tenant_id')->nullable()->index();
            $table->timestamp('last_interacted_at')->nullable();
            $table->timestamps();
            $table->unique(['phone_number_id', 'customer_wa_id'], 'wa_customer_context_unique');
        });

        Schema::connection('central')->create('whatsapp_booking_salon_switch_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('phone_number_id', 80);
            $table->string('customer_wa_id', 40)->index();
            $table->uuid('from_tenant_id')->nullable()->index();
            $table->uuid('to_tenant_id')->index();
            $table->string('shop_code', 20);
            $table->string('action', 16);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['phone_number_id', 'customer_wa_id', 'created_at'], 'wa_salon_history_customer_idx');
        });
    }

    public function down(): void
    {
        $central = Schema::connection('central')->getConnection();
        if ($central->table('whatsapp_booking_salon_switch_history')->exists()
            || $central->table('whatsapp_booking_customer_contexts')->exists()
            || $central->table('business_whatsapp_settings')
                ->whereNull('waba_id')->orWhereNull('phone_number_id')->orWhereNull('access_token')->exists()) {
            throw new RuntimeException(
                'Cannot roll back shared WhatsApp routing while shared-mode settings or customer history exist. '
                . 'Export the data and remove shared-mode settings before retrying the rollback.'
            );
        }

        Schema::connection('central')->dropIfExists('whatsapp_booking_salon_switch_history');
        Schema::connection('central')->dropIfExists('whatsapp_booking_customer_contexts');

        Schema::connection('central')->table('business_whatsapp_settings', function (Blueprint $table) {
            $table->dropUnique('business_whatsapp_settings_shop_code_unique');
            $table->dropColumn('shop_code');
            $table->string('waba_id', 80)->nullable(false)->change();
            $table->string('phone_number_id', 80)->nullable(false)->change();
            $table->longText('access_token')->nullable(false)->change();
            $table->unique('phone_number_id');
        });
    }
};
