<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('business_subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('paid_additional_branches')->default(0)->after('active_branches_count');
        });

        Schema::connection('central')->table('subscription_renewals', function (Blueprint $table) {
            $table->string('purpose', 32)->default('subscription')->after('plan_id');
            $table->unsignedInteger('branch_count')->nullable()->after('purpose');
            $table->string('previous_subscription_status', 32)->nullable()->after('branch_count');
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('subscription_renewals', function (Blueprint $table) {
            $table->dropColumn(['purpose', 'branch_count', 'previous_subscription_status']);
        });

        Schema::connection('central')->table('business_subscriptions', function (Blueprint $table) {
            $table->dropColumn('paid_additional_branches');
        });
    }
};
