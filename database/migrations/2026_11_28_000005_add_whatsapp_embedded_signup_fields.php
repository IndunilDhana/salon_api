<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('business_whatsapp_settings', function (Blueprint $table) {
            $table->string('phone_number', 40)->nullable()->after('phone_number_id');
            $table->timestamp('token_expires_at')->nullable()->after('access_token');
            $table->string('connection_type', 40)->default('cloud_api')->after('token_expires_at');
            $table->string('connection_status', 32)->default('reauthorization_required')->after('connection_type');
            $table->boolean('is_webhook_subscribed')->default(false)->after('connection_status');
            $table->timestamp('connected_at')->nullable()->after('enabled');
            $table->timestamp('last_webhook_received_at')->nullable()->after('connected_at');
        });

        Schema::connection('central')->create('business_whatsapp_signup_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->string('session_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('business_whatsapp_signup_sessions');
        Schema::connection('central')->table('business_whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn([
                'phone_number', 'token_expires_at', 'connection_type', 'connection_status',
                'is_webhook_subscribed', 'connected_at', 'last_webhook_received_at',
            ]);
        });
    }
};
