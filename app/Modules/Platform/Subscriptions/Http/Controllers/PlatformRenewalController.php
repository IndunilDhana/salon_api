<?php

namespace App\Modules\Platform\Subscriptions\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionRenewal;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\RenewalApprovedNotification;
use App\Notifications\RenewalRejectedNotification;
use App\Modules\Platform\Subscriptions\Http\Requests\ReviewSubscriptionRenewalRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformRenewalController extends Controller
{
    use AuthorizesRequests;
    public function index()
    {
        $this->authorize('viewAny', SubscriptionRenewal::class);

        $renewals = SubscriptionRenewal::query()
            ->with(['tenant', 'subscription', 'plan'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $renewals->map(fn (SubscriptionRenewal $renewal) => $renewal->toArray())->values()], 200);
    }

    public function update(ReviewSubscriptionRenewalRequest $request, string $id)
    {
        $renewal = SubscriptionRenewal::query()->whereKey($id)->firstOrFail();
        $this->authorize('update', $renewal);

        $status = $request->validated('status');
        if ($renewal->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['This renewal request is no longer pending review.'],
            ]);
        }

        return response()->json([
            'data' => DB::transaction(function () use ($request, $renewal, $status) {
                $renewal->update([
                    'status' => $status,
                    'review_notes' => $request->validated('review_notes'),
                    'reviewed_by_user_id' => $request->user()->id,
                    'reviewed_at' => now()->utc(),
                ]);

                if ($status === 'approved') {
                    $this->approve($renewal);
                }

                if ($status === 'rejected') {
                    $this->reject($renewal);
                }

                return $renewal->fresh()->toArray();
            }),
            'message' => $status === 'approved' ? 'The renewal request was approved.' : 'The renewal request was rejected.',
        ]);
    }

    private function approve(SubscriptionRenewal $renewal): void
    {
        $subscription = $renewal->subscription()->lockForUpdate()->firstOrFail();
        $plan = SubscriptionPlan::query()->whereKey($renewal->plan_id ?? $subscription->plan_id)->first();
        if (! $plan || ! $plan->active) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected package is no longer available.'],
            ]);
        }
        $now = CarbonImmutable::now('UTC');

        if ($renewal->purpose === 'branch_addition') {
            $extraBranches = max(0,
                (int) ($subscription->active_branches_count ?? 1)
                - (int) ($subscription->included_branches ?? 1),
            );
            $periodStillActive = $subscription->current_period_end->greaterThan($now);
            $paidBranches = $periodStillActive
                ? min($extraBranches, (int) ($subscription->paid_additional_branches ?? 0) + (int) ($renewal->branch_count ?? 0))
                : (int) ($subscription->paid_additional_branches ?? 0);

            $subscription->update([
                'status' => $this->periodStatus($subscription, $now, $renewal->previous_subscription_status),
                'paid_additional_branches' => $paidBranches,
                'access_allowed' => $periodStillActive || $now->lessThanOrEqualTo($subscription->grace_period_ends_at),
            ]);
        } else {

            $intervalMonths = ($plan->billing_interval === 'year') ? 12 : 1;
            $baseDate = ($renewal->type === 'early' && $subscription->current_period_end?->greaterThan($now))
                ? CarbonImmutable::instance($subscription->current_period_end)
                : $now;

            $newEnd = $baseDate->addMonthsNoOverflow($intervalMonths);
            $graceEnd = $newEnd->addDays(7);
            $activeBranches = max(1, (int) ($subscription->active_branches_count ?? 1));
            $includedBranches = (int) ($plan->included_branches ?? 1);
            $pricePerExtraBranch = (int) ($plan->price_per_additional_branch_minor ?? 0);
            $extraBranches = max(0, $activeBranches - $includedBranches);
            $additionalBranchFee = $extraBranches * $pricePerExtraBranch;
            $intervalMultiplier = $plan->billing_interval === 'year' ? 12 : 1;

            $subscription->update([
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'base_price_minor' => $plan->price_minor,
            'included_branches' => $includedBranches,
            'price_per_additional_branch_minor' => $pricePerExtraBranch,
            'active_branches_count' => $activeBranches,
            'additional_branch_fee_minor' => $additionalBranchFee,
            'paid_additional_branches' => $extraBranches,
            'price_minor' => (int) $plan->price_minor + $additionalBranchFee * $intervalMultiplier,
            'currency' => $plan->currency,
            'billing_interval' => $plan->billing_interval,
            'features' => $plan->features,
            'status' => 'active',
            'current_period_start' => $now,
            'current_period_end' => $newEnd,
            'grace_period_ends_at' => $graceEnd,
            'access_allowed' => true,
            ]);
        }

        $ownerIds = DB::connection('central')
            ->table('memberships')
            ->join('tenant_roles', function ($join) {
                $join->on('memberships.tenant_id', '=', 'tenant_roles.tenant_id')
                    ->on('memberships.role_id', '=', 'tenant_roles.id');
            })
            ->where('memberships.tenant_id', $renewal->tenant_id)
            ->where('tenant_roles.is_owner', true)
            ->pluck('memberships.user_id');

        User::whereIn('id', $ownerIds)->get()->each(fn (User $user) => $user->notify(new RenewalApprovedNotification($renewal->fresh())));
    }

    private function reject(SubscriptionRenewal $renewal): void
    {
        $now = CarbonImmutable::now('UTC');
        $subscription = $renewal->subscription;
        if ($subscription) {
            $subscription->update([
                'status' => $this->periodStatus($subscription, $now, $renewal->previous_subscription_status),
                'access_allowed' => $subscription->grace_period_ends_at
                    && $now->lessThanOrEqualTo($subscription->grace_period_ends_at),
            ]);
        }

        $ownerIds = DB::connection('central')
            ->table('memberships')
            ->join('tenant_roles', function ($join) {
                $join->on('memberships.tenant_id', '=', 'tenant_roles.tenant_id')
                    ->on('memberships.role_id', '=', 'tenant_roles.id');
            })
            ->where('memberships.tenant_id', $renewal->tenant_id)
            ->where('tenant_roles.is_owner', true)
            ->pluck('memberships.user_id');

        User::whereIn('id', $ownerIds)->get()->each(fn (User $user) => $user->notify(new RenewalRejectedNotification($renewal->fresh())));
    }

    private function periodStatus(BusinessSubscription $subscription, CarbonImmutable $now, ?string $previousStatus): string
    {
        if ($subscription->current_period_end->greaterThan($now)) {
            return in_array($previousStatus, ['trialing', 'active'], true) ? $previousStatus : 'active';
        }
        if ($subscription->grace_period_ends_at && $now->lessThanOrEqualTo($subscription->grace_period_ends_at)) {
            return 'grace_period';
        }
        return 'expired';
    }
}
