<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('subscription_renewals', function (Blueprint $table) {
            $table->foreignUuid('plan_id')->nullable()->after('subscription_id')->constrained('subscription_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('subscription_renewals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });
    }
};
