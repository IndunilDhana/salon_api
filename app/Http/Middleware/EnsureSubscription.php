<?php

namespace App\Http\Middleware;

use App\Infrastructure\Tenancy\TenantContext;
use App\Modules\Shared\Subscriptions\Contracts\SubscriptionReaderInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnsureSubscription
{
    public function handle(Request $request, Closure $next, ?string $feature = null)
    {
        $summary = app(SubscriptionReaderInterface::class)->summary(app(TenantContext::class)->tenant->subscription);
        if (! $summary || ! $summary['access_allowed']) {
            return response()->json(['message' => 'This business needs an active subscription. Open Subscription to review your access.', 'code' => 'subscription_required'], 403);
        }
        if ($feature !== null && ! in_array($feature, $summary['features'], true)) {
            return response()->json(['message' => 'This feature is not included in the business subscription.', 'code' => 'feature_not_in_plan', 'feature' => $feature], 403);
        }

        $context = app(TenantContext::class);
        if ($feature !== 'branches' && $context->branchId !== null) {
            $includedBranches = (int) ($summary['included_branches'] ?? 1);
            $paidAdditionalBranches = (int) ($summary['paid_additional_branches'] ?? 0);
            $activeBranchIds = DB::connection('tenant')->table('branches')
                ->where('tenant_id', $context->id())
                ->where('active', true)
                ->orderByDesc('is_main')
                ->orderBy('created_at')
                ->orderBy('id')
                ->pluck('id')
                ->values();
            $branchPosition = $activeBranchIds->search($context->branchId);
            if ($branchPosition !== false && $branchPosition >= $includedBranches + $paidAdditionalBranches) {
                return response()->json([
                    'message' => 'This additional branch is locked until its payment slip is approved. Submit its prorated branch payment from Subscription.',
                    'code' => 'branch_payment_required',
                ], 403);
            }
        }

        return $next($request);
    }
}
