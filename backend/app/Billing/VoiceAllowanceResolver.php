<?php

namespace App\Billing;

use App\Enums\BillingInterval;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Reads a learner's voice allowance from their subscription and their sessions.
 *
 * Nothing is stored as a "minutes used" counter: the sessions are the ledger,
 * and `duration_sec` is what the voice agent reports when a room finishes. A
 * counter would have to be kept in sync with every webhook, retry and abandoned
 * room; summing the sessions cannot drift from the sessions.
 */
final class VoiceAllowanceResolver
{
    public function __construct(private readonly PlanCatalogue $plans) {}

    public function for(User $user): VoiceAllowance
    {
        $subscription = $user->subscriptions()
            ->whereNotIn('status', ['canceled', 'incomplete_expired'])
            ->orderByRaw("CASE WHEN status IN ('active', 'trialing') THEN 0 ELSE 1 END")
            ->latest('id')
            ->first();

        if (! $subscription instanceof Subscription) {
            return $this->freeAllowance($user);
        }

        $plan = $this->plans->find($subscription->plan_code);

        // A subscription whose plan vanished from config cannot grant minutes.
        // Falling back to the free allowance is safer than granting a tier that
        // no longer exists; `billingOverview` still reports the subscription.
        if ($plan === null) {
            return $this->freeAllowance($user);
        }

        [$windowStart, $windowEnd] = $this->usageWindow($subscription);

        return new VoiceAllowance(
            planCode: $plan->code,
            status: $subscription->status,
            interval: BillingInterval::tryFrom($subscription->billing_interval),
            includedSeconds: $plan->monthlySeconds,
            usedSeconds: $this->usedSeconds($user, $windowStart, $windowEnd),
            resetsAt: $windowEnd,
            currentPeriodEnd: $subscription->current_period_end?->toImmutable(),
            cancelAtPeriodEnd: $subscription->cancel_at_period_end,
            hasSubscription: true,
        );
    }

    /**
     * Refuse a new session when the learner has no minutes left or the
     * subscription behind them is not in a paying state.
     *
     * Returns the resolved allowance so callers (e.g. session dispatch) can
     * cap the new room's duration to the remaining balance before inserting
     * the new pending row.
     *
     * @throws VoiceMinutesExhausted
     * @throws VoiceSubscriptionInactive
     */
    public function ensureCanStart(User $user): VoiceAllowance
    {
        $allowance = $this->for($user);

        if ($allowance->hasSubscription && ! $allowance->isActive()) {
            throw VoiceSubscriptionInactive::forStatus((string) $allowance->status);
        }

        if ($allowance->isExhausted()) {
            throw VoiceMinutesExhausted::fromAllowance($allowance);
        }

        return $allowance;
    }

    private function freeAllowance(User $user): VoiceAllowance
    {
        // The free allowance is monthly too, anchored on the day the learner
        // registered. A calendar month would hand a learner who joins on the
        // 28th three days of allowance and then a full one; the registration
        // anniversary is the same window paid plans use.
        [$windowStart, $windowEnd] = $this->monthlyWindow(
            CarbonImmutable::instance($user->created_at ?? now())
        );

        return new VoiceAllowance(
            planCode: 'free',
            status: null,
            interval: null,
            includedSeconds: (int) config('billing.free_seconds', 1800),
            usedSeconds: $this->usedSeconds($user, $windowStart, $windowEnd),
            resetsAt: $windowEnd,
            currentPeriodEnd: null,
            cancelAtPeriodEnd: false,
            hasSubscription: false,
        );
    }

    /**
     * The monthly allowance window that contains "now".
     *
     * The anchor is the subscription's first day, so a learner who subscribes
     * on the 20th gets a fresh allowance on the 20th rather than at a calendar
     * month boundary that would give them a short first period. A yearly
     * subscription is charged once but still resets monthly.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function usageWindow(Subscription $subscription): array
    {
        $anchor = $subscription->usage_anchor_at
            ?? $subscription->current_period_start
            ?? $subscription->created_at
            ?? now();

        return $this->monthlyWindow(CarbonImmutable::instance($anchor));
    }

    /**
     * The monthly window that contains "now", anchored on one day.
     *
     * Both bounds are computed directly from `$anchor` (rather than stepping
     * `$start->addMonthsNoOverflow(1)`) so an end-of-month anchor (29th–31st)
     * recovers its original day in longer months and `$start <= $now < $end`
     * always holds across short months.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function monthlyWindow(CarbonImmutable $anchor): array
    {
        $now = CarbonImmutable::now();

        if ($now->lessThanOrEqualTo($anchor)) {
            return [$anchor, $anchor->addMonthsNoOverflow(1)];
        }

        $months = max(0, (int) floor($anchor->diffInMonths($now)));

        while ($anchor->addMonthsNoOverflow($months + 1)->lessThanOrEqualTo($now)) {
            $months++;
        }

        while ($months > 0 && $anchor->addMonthsNoOverflow($months)->greaterThan($now)) {
            $months--;
        }

        return [
            $anchor->addMonthsNoOverflow($months),
            $anchor->addMonthsNoOverflow($months + 1),
        ];
    }

    /**
     * Seconds the learner has already used in a window.
     *
     * A session that has not reported its final duration yet still consumes
     * allowance, otherwise ten parallel starts would all pass the check before
     * the first room finished. Its elapsed time is capped at the session limit,
     * which is the most it can ever cost.
     */
    private function usedSeconds(
        User $user,
        ?CarbonImmutable $windowStart = null,
        ?CarbonImmutable $windowEnd = null,
    ): int {
        $query = $user->voiceSessions();

        if ($windowStart !== null) {
            $query->where('created_at', '>=', $windowStart);
        }

        if ($windowEnd !== null) {
            $query->where('created_at', '<', $windowEnd);
        }

        $completed = (int) (clone $query)->sum('duration_sec');

        $sessionLimit = (int) config('voice.max_session_seconds', 900);

        $inFlightCount = (clone $query)
            ->whereNull('duration_sec')
            ->whereIn('status', ['pending', 'active'])
            ->count();

        return $completed + ($inFlightCount * $sessionLimit);
    }
}
