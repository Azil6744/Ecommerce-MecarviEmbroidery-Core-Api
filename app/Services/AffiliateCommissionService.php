<?php

namespace App\Services;

use App\Models\EcommerceAffiliate;
use App\Models\EcommerceReferral;
use App\Models\EcommerceReferralCommission;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Central place for affiliate rules: settings, commission creation (pending),
 * admin approval / decline, wallet release, fraud checks and first-purchase vs
 * recurring logic. Everything is driven by the dynamic affiliate settings.
 */
class AffiliateCommissionService
{
    public const SOURCE_ORDER = 'order';
    public const SOURCE_MEMBERSHIP = 'membership';
    public const SOURCE_GIFT_CARD = 'gift_card';
    /** Flat referrer bonus, created (pending) only after the referred user's first valid paid purchase. */
    public const SOURCE_SIGNUP = 'signup';

    public static function defaults(?SiteSetting $settings = null): array
    {
        return [
            'program_active' => true,
            'allow_registrations' => true,

            'registration_type' => 'Open to Everyone',
            'require_admin_approval' => true,
            'require_tax_info' => true,
            'require_payout_method' => true,

            'referral_attribution' => 'Last Affiliate Click',
            'cookie_duration' => 30,

            'commission_eligible' => 'Immediately upon Order Placement',
            'holding_period' => 30,
            'cancelled_orders_action' => 'Automatically Void Commission',
            'partially_refunded_action' => 'Adjust Commission Proportionally',

            'earn_order' => true,
            'earn_order_rate_type' => 'Percentage',
            'referral_commission_percentage' => $settings ? (float) ($settings->referral_commission_percentage ?? 10.00) : 10.00,

            'earn_sign_referrer' => true,
            'earn_sign_referrer_rate_type' => 'Flat Amount ($)',
            'referral_reward_referrer' => $settings ? (float) ($settings->referral_reward_referrer ?? 10.00) : 10.00,

            'earn_sign_referee' => true,
            'earn_sign_referee_rate_type' => 'Flat Amount ($)',
            'referral_reward_referee' => $settings ? (float) ($settings->referral_reward_referee ?? 5.00) : 5.00,

            'earn_membership' => true,
            'earn_membership_rate_type' => 'Percentage',
            'earn_membership_value' => 10.00,

            'earn_gift_card' => true,
            'earn_gift_card_rate_type' => 'Percentage',
            'earn_gift_card_value' => 10.00,

            // First purchase only by default. When enabled, the referrer keeps earning on
            // every purchase of the referred user for `recurring_duration_days` days
            // counted from that user's first purchase.
            'recurring_commissions' => false,
            'recurring_duration_days' => 30,

            'max_commission' => true,
            'max_commission_amount' => 500.00,

            'payout_methods' => [
                'paypal' => true,
                'bank_transfer' => true,
                'mecarvi_wallet' => true,
                'cash_app' => true,
            ],
            'require_min_payout' => true,
            'min_payout_amount' => 50.00,
            'payout_processing_mode' => 'Manual Approval',
            'payout_schedule' => 'Monthly',
            'payout_day' => '1st of each month',

            'detect_duplicate' => true,
            'block_self_referrals' => true,
            'monitor_suspicious' => true,
            'require_unique_ip' => false,
            'auto_disable_fraud' => true,
            'high_commission_review' => true,
            'review_threshold' => 500.00,
        ];
    }

    public static function settings(): array
    {
        $row = SiteSetting::first();
        $stored = [];
        if ($row && !empty($row->affiliate_settings)) {
            $stored = is_array($row->affiliate_settings)
                ? $row->affiliate_settings
                : (json_decode($row->affiliate_settings, true) ?: []);
        }

        $merged = array_merge(self::defaults($row), $stored);

        // Legacy columns remain the source of truth until the JSON blob overrides them.
        if ($row) {
            foreach (['referral_commission_percentage', 'referral_reward_referrer', 'referral_reward_referee'] as $key) {
                if ($row->{$key} !== null && !array_key_exists($key, $stored)) {
                    $merged[$key] = (float) $row->{$key};
                }
            }
        }

        return $merged;
    }

    public static function flag(array $settings, string $key): bool
    {
        return filter_var($settings[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Unique, hard-to-guess referral code. */
    public static function generateCode(?User $user = null): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $user->name ?? 'REF') ?: 'REF', 0, 3));
        do {
            $code = str_pad($prefix, 3, 'X') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        } while (EcommerceAffiliate::where('affiliate_code', $code)->exists());

        return $code;
    }

    /** Every user gets exactly one referral code / link. */
    public static function ensureAffiliateFor(User $user): EcommerceAffiliate
    {
        return EcommerceAffiliate::firstOrCreate(
            ['user_id' => $user->id],
            [
                'affiliate_code' => self::generateCode($user),
                'total_earnings' => 0,
                'total_referrals' => 0,
                'status' => 'Active',
            ]
        );
    }

    /**
     * Ensure every referral with a positive referrer signup reward has a corresponding
     * EcommerceReferralCommission row (source_type = 'signup') so it appears in commission
     * lists, member details, and payout breakdowns with a real commission ID.
     */
    public static function syncSignupCommissions(?int $referrerId = null): void
    {
        try {
            $query = EcommerceReferral::where('reward_amount_referrer', '>', 0)
                ->whereNotNull('referrer_id')
                ->whereNotNull('referred_id');

            if ($referrerId !== null) {
                $query->where('referrer_id', $referrerId);
            }

            $referrals = $query->get();
            foreach ($referrals as $ref) {
                $sourceRef = 'signup-referral-' . $ref->id;
                $exists = EcommerceReferralCommission::where('referrer_id', $ref->referrer_id)
                    ->where('referred_id', $ref->referred_id)
                    ->where('source_type', self::SOURCE_SIGNUP)
                    ->exists();

                if (!$exists) {
                    $comm = new EcommerceReferralCommission([
                        'referrer_id' => $ref->referrer_id,
                        'referred_id' => $ref->referred_id,
                        'order_id' => null,
                        'source_type' => self::SOURCE_SIGNUP,
                        'source_ref' => $sourceRef,
                        'order_amount' => 0.00,
                        'commission_percentage' => 0.00,
                        'commission_amount' => (float) $ref->reward_amount_referrer,
                        'status' => 'completed',
                        'approved_at' => $ref->created_at ?? now(),
                        'payout_at' => $ref->created_at ?? now(),
                    ]);
                    if ($ref->created_at) {
                        $comm->created_at = $ref->created_at;
                        $comm->updated_at = $ref->updated_at ?? $ref->created_at;
                    }
                    $comm->save();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('syncSignupCommissions warning: ' . $e->getMessage());
        }
    }

    /**
     * Record a pending commission for a paid purchase made by $buyer.
     * Returns the commission, or null when nothing is earned.
     */
    public static function record(
        User $buyer,
        string $sourceType,
        string $sourceRef,
        float $amount,
        ?int $orderId = null,
        ?string $ip = null
    ): ?EcommerceReferralCommission {
        try {
            return DB::transaction(function () use ($buyer, $sourceType, $sourceRef, $amount, $orderId, $ip) {
                $s = self::settings();

                if (!self::flag($s, 'program_active') || $amount <= 0) {
                    return null;
                }

                $earnKey = ['order' => 'earn_order', 'membership' => 'earn_membership', 'gift_card' => 'earn_gift_card'][$sourceType] ?? null;
                if (!$earnKey || !self::flag($s, $earnKey)) {
                    return null;
                }

                // detect_duplicate: never pay twice for the same purchase.
                if (EcommerceReferralCommission::where('source_type', $sourceType)->where('source_ref', $sourceRef)->exists()) {
                    return null;
                }

                $referral = EcommerceReferral::where('referred_id', $buyer->id)
                    ->orWhere(function ($q) use ($buyer) {
                        $q->whereNull('referred_id')->where('referred_email', strtolower(trim($buyer->email)));
                    })
                    ->lockForUpdate()
                    ->first();

                if (!$referral || !$referral->referrer_id) {
                    return null;
                }
                if (is_null($referral->referred_id)) {
                    $referral->update(['referred_id' => $buyer->id]);
                }

                $affiliate = EcommerceAffiliate::where('user_id', $referral->referrer_id)->first();
                if ($affiliate && $affiliate->status !== 'Active') {
                    return null;
                }

                // First purchase vs. recurring window.
                if ($referral->first_purchase_at) {
                    if (!self::flag($s, 'recurring_commissions')) {
                        return null;
                    }
                    $days = max(0, (int) ($s['recurring_duration_days'] ?? 30));
                    if ($referral->first_purchase_at->copy()->addDays($days)->isPast()) {
                        return null;
                    }
                }

                [$rateType, $rateValue] = match ($sourceType) {
                    'membership' => [$s['earn_membership_rate_type'], (float) $s['earn_membership_value']],
                    'gift_card' => [$s['earn_gift_card_rate_type'], (float) $s['earn_gift_card_value']],
                    default => [$s['earn_order_rate_type'], (float) $s['referral_commission_percentage']],
                };
                $isPercent = stripos((string) $rateType, 'percent') !== false;
                $commission = $isPercent ? round($amount * ($rateValue / 100), 2) : round($rateValue, 2);

                if (self::flag($s, 'max_commission') && (float) $s['max_commission_amount'] > 0) {
                    $commission = min($commission, (float) $s['max_commission_amount']);
                }
                if ($commission <= 0) {
                    return null;
                }

                $base = [
                    'referrer_id' => $referral->referrer_id,
                    'referred_id' => $buyer->id,
                    'order_id' => $orderId,
                    'source_type' => $sourceType,
                    'source_ref' => $sourceRef,
                    'order_amount' => $amount,
                    'commission_percentage' => $isPercent ? $rateValue : 0,
                    'commission_amount' => $commission,
                ];

                // ---- Fraud & security ----
                $fraud = null;
                if (self::flag($s, 'block_self_referrals') && (int) $referral->referrer_id === (int) $buyer->id) {
                    $fraud = 'Self referral blocked';
                } elseif (self::flag($s, 'require_unique_ip') && $referral->ip_address
                    && EcommerceReferral::where('referrer_id', $referral->referrer_id)
                        ->where('id', '!=', $referral->id)
                        ->where('ip_address', $referral->ip_address)->exists()) {
                    $fraud = 'Multiple referrals from the same IP address';
                } elseif (self::flag($s, 'monitor_suspicious')
                    && EcommerceReferralCommission::where('referrer_id', $referral->referrer_id)
                        ->where('created_at', '>=', now()->subDay())->count() >= 20) {
                    $fraud = 'Suspicious activity: too many commissions in 24 hours';
                }

                if ($fraud) {
                    Log::warning("Affiliate fraud check: {$fraud} (referrer {$referral->referrer_id}, {$sourceType} {$sourceRef})");
                    if (self::flag($s, 'auto_disable_fraud') && $affiliate) {
                        $affiliate->update(['status' => 'Inactive']);
                    }

                    return EcommerceReferralCommission::create($base + [
                        'status' => 'declined',
                        'declined_at' => now(),
                        'decline_reason' => $fraud,
                        'flagged' => true,
                        'flag_reason' => $fraud,
                    ]);
                }

                $flagged = self::flag($s, 'high_commission_review') && $commission >= (float) $s['review_threshold'];

                $record = EcommerceReferralCommission::create($base + [
                    'status' => 'pending', // admin must approve or decline
                    'payout_at' => null,
                    'flagged' => $flagged,
                    'flag_reason' => $flagged ? 'High commission requires review' : null,
                ]);

                if (!$referral->first_purchase_at) {
                    $referral->update(['first_purchase_at' => now()]);
                }

                return $record;
            });
        } catch (\Throwable $e) {
            Log::error('Affiliate commission failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Admin approves. Credits immediately unless a holding period is configured. */
    public static function approve(EcommerceReferralCommission $c, ?int $adminId = null, bool $releaseNow = false): EcommerceReferralCommission
    {
        if ($c->status === 'approved') {
            throw new \DomainException("Commission is already approved. Approved commissions are final.");
        }
        if ($c->status === 'declined') {
            throw new \DomainException("Declined commissions cannot be approved. Decline is final and cannot be reversed.");
        }
        if (!in_array($c->status, ['pending'], true)) {
            throw new \DomainException("Only pending commissions can be approved (current status: {$c->status}).");
        }

        $s = self::settings();
        $hold = (int) ($s['holding_period'] ?? 0);
        $eligible = $s['commission_eligible'] ?? 'After Order Is Completed';
        if ($eligible === 'After 14 Days Return Window') {
            $hold = max($hold, 14);
        }

        $c->update([
            'status' => 'approved',
            'approved_at' => now(),
            'approved_by' => $adminId,
            'payout_at' => ($hold > 0 && !$releaseNow) ? now()->addDays($hold) : now(),
        ]);

        if ($hold <= 0 || $releaseNow) {
            self::credit($c);
        }

        return $c->fresh();
    }

    public static function decline(EcommerceReferralCommission $c, ?int $adminId = null, ?string $reason = null): EcommerceReferralCommission
    {
        if ($c->status === 'declined') {
            throw new \DomainException("Commission is already declined. Decline is final and cannot be reversed.");
        }
        if ($c->status === 'approved') {
            throw new \DomainException("Approved commissions cannot be declined. Approved commissions are final.");
        }
        if (!in_array($c->status, ['pending'], true)) {
            throw new \DomainException("Commission can no longer be declined (current status: {$c->status}).");
        }

        $c->update([
            'status' => 'declined',
            'declined_at' => now(),
            'declined_by' => $adminId,
            'decline_reason' => $reason,
        ]);

        self::resetFirstPurchaseIfNone((int) $c->referrer_id, (int) $c->referred_id);

        return $c->fresh();
    }

    /** Amount still owed to the referrer after refunds / reversals. */
    public static function netAmount(EcommerceReferralCommission $c): float
    {
        return max(0.0, round((float) $c->commission_amount - (float) $c->refunded_amount, 2));
    }

    /**
     * Release an approved commission into the referrer's affiliate earnings balance (idempotent,
     * approved only). Earnings stay separate from the wallet until the affiliate converts them
     * (AffiliatePayoutService::convertToWallet) or withdraws them to the bank.
     */
    public static function credit(EcommerceReferralCommission $c): bool
    {
        return DB::transaction(function () use ($c) {
            $c = EcommerceReferralCommission::lockForUpdate()->find($c->id);
            if (!$c || $c->status !== 'approved') {
                return false;
            }

            $amount = self::netAmount($c);
            $referrer = User::lockForUpdate()->find($c->referrer_id);
            if ($referrer && $amount > 0) {
                $referrer->affiliate?->increment('total_earnings', $amount);
            }

            $c->update([
                'status' => 'completed',
                'approved_at' => $c->approved_at ?? now(),
                'payout_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * Claw back (part of) a commission that was already credited to the wallet.
     * Cumulative: can never exceed the original commission. Throws DomainException when not allowed.
     */
    public static function reverse(EcommerceReferralCommission $c, float $amount, string $reason, string $kind = 'Affiliate Reversal'): EcommerceReferralCommission
    {
        return DB::transaction(function () use ($c, $amount, $reason, $kind) {
            $c = EcommerceReferralCommission::lockForUpdate()->find($c->id);
            if (!$c || !in_array($c->status, ['completed', 'partially_reversed'], true)) {
                throw new \DomainException('Only commissions already released to affiliate earnings can be reversed. Decline pending commissions instead.');
            }

            $amount = round($amount, 2);
            $remaining = self::netAmount($c);
            if ($amount <= 0) {
                throw new \DomainException('Reversal amount must be greater than zero.');
            }
            if ($amount > $remaining + 0.001) {
                throw new \DomainException('Reversal amount ($' . number_format($amount, 2) . ') exceeds the remaining reversible amount ($' . number_format($remaining, 2) . ').');
            }
            $amount = min($amount, $remaining);

            // Claw back from the unspent affiliate earnings first; only what was already converted
            // into the wallet (or paid out) is taken from the wallet.
            $affiliate = EcommerceAffiliate::where('user_id', $c->referrer_id)->lockForUpdate()->first();
            $fromEarnings = $affiliate ? min($amount, AffiliatePayoutService::availableBalance($affiliate)) : 0.0;
            $fromWallet = round($amount - $fromEarnings, 2);
            if ($fromWallet > 0.001) {
                $ok = WalletService::adjustWallet(
                    (int) $c->referrer_id,
                    $fromWallet,
                    'Affiliate Deduction',
                    $reason,
                    'affiliate-reversal-' . $c->id . '-' . number_format((float) $c->refunded_amount + $amount, 2, '.', '')
                );
                if (!$ok) {
                    throw new \DomainException('Could not debit the affiliate wallet (insufficient balance or wallet service unavailable). Nothing was changed.');
                }
                if ($affiliate && (float) $affiliate->converted_to_wallet > 0) {
                    // That part of the converted earnings has now left the wallet again.
                    $affiliate->converted_to_wallet = max(0, round((float) $affiliate->converted_to_wallet - $fromWallet, 2));
                }
            }

            $newRefunded = round((float) $c->refunded_amount + $amount, 2);
            $c->update([
                'refunded_amount' => $newRefunded,
                'status' => $newRefunded >= (float) $c->commission_amount - 0.001 ? 'reversed' : 'partially_reversed',
            ]);

            if ($affiliate) {
                $affiliate->total_earnings = max(0, round((float) $affiliate->total_earnings - $amount, 2));
                $affiliate->save();
            }

            return $c->fresh();
        });
    }

    /**
     * If a referred user no longer has any live purchase commission, their next valid purchase
     * must count as the first one again; the one-off signup bonus is withdrawn with it.
     */
    public static function resetFirstPurchaseIfNone(?int $referrerId, ?int $referredId): void
    {
        if (!$referrerId || !$referredId) {
            return;
        }

        $live = EcommerceReferralCommission::where('referrer_id', $referrerId)
            ->where('referred_id', $referredId)
            ->where('source_type', '!=', self::SOURCE_SIGNUP)
            ->whereIn('status', ['pending', 'approved', 'completed', 'partially_reversed'])
            ->exists();
        if ($live) {
            return;
        }

        EcommerceReferralCommission::where('referrer_id', $referrerId)
            ->where('referred_id', $referredId)
            ->where('source_type', self::SOURCE_SIGNUP)
            ->whereIn('status', ['pending', 'approved'])
            ->get()
            // One by one, so the affiliate is told about it.
            ->each(fn ($reward) => $reward->update(['status' => 'void', 'decline_reason' => 'Referred purchase voided', 'declined_at' => now()]));

        EcommerceReferral::where('referrer_id', $referrerId)
            ->where('referred_id', $referredId)
            ->update(['first_purchase_at' => null]);
    }

    /** Void / claw back commissions for a cancelled or refunded order. */
    public static function voidForOrder(int $orderId, string $reason): int
    {
        $s = self::settings();
        $action = $s['cancelled_orders_action'] ?? 'Automatically Void Commission';
        if (stripos((string) $action, 'manual') !== false) {
            return EcommerceReferralCommission::where('order_id', $orderId)
                ->whereIn('status', ['pending', 'approved', 'completed', 'partially_reversed'])
                ->update([
                    'flagged' => true,
                    'flag_reason' => $reason . ' (Requires manual review)',
                ]);
        }

        $count = 0;
        $pairs = [];
        $rows = EcommerceReferralCommission::where('order_id', $orderId)
            ->whereIn('status', ['pending', 'approved', 'completed', 'partially_reversed'])
            ->get();

        foreach ($rows as $c) {
            $pairs[$c->referrer_id . ':' . $c->referred_id] = [$c->referrer_id, $c->referred_id];

            if (in_array($c->status, ['pending', 'approved'], true)) {
                $c->update(['status' => 'void', 'decline_reason' => $reason, 'declined_at' => now()]);
                $count++;
                continue;
            }

            // Already released: claw the remaining amount back (affiliate earnings first, then wallet).
            try {
                \App\Support\CustomerEmailTriggers::$commissionReason = $reason; // for the email about it
                self::reverse($c, self::netAmount($c), "Commission clawback: {$reason} (order {$orderId})", 'Affiliate Deduction');
                $count++;
            } catch (\Throwable $e) {
                Log::warning("Affiliate clawback failed for commission {$c->id}: " . $e->getMessage());
                $c->update(['flagged' => true, 'flag_reason' => $reason . ' - clawback failed, manual review required']);
            } finally {
                \App\Support\CustomerEmailTriggers::$commissionReason = null;
            }
        }

        foreach ($pairs as [$referrerId, $referredId]) {
            self::resetFirstPurchaseIfNone($referrerId, $referredId);
        }

        return $count;
    }
}
