<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use App\Models\EcommerceVoucher;
use App\Models\EcommerceVoucherLog;
use App\Models\EcommerceVoucherSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class VoucherService
{
    /**
     * Validate a list of voucher codes for an order total and channel ('online' | 'pos').
     * Returns ['valid' => bool, 'message' => ?string, 'vouchers' => array, 'total_applied' => float].
     */
    public static function validateForOrder(array $codes, float $orderTotal, string $channel = 'online'): array
    {
        $codes = array_values(array_unique(array_filter(array_map(fn ($c) => strtoupper(trim((string) $c)), $codes))));
        if (empty($codes)) {
            return ['valid' => true, 'message' => null, 'vouchers' => [], 'total_applied' => 0.0];
        }

        $settings = EcommerceVoucherSetting::current();

        if ($channel === 'pos' && empty($settings['channel_in_store_pos'])) {
            return ['valid' => false, 'message' => 'In-store POS voucher redemption is disabled.', 'vouchers' => [], 'total_applied' => 0.0];
        }
        if ($channel !== 'pos' && empty($settings['channel_online_checkout'])) {
            return ['valid' => false, 'message' => 'Online checkout voucher redemption is disabled.', 'vouchers' => [], 'total_applied' => 0.0];
        }

        $maxPerOrder = (int) ($settings['max_per_order'] ?? 0);
        if ($maxPerOrder > 0 && count($codes) > $maxPerOrder) {
            return [
                'valid' => false,
                'message' => "You can apply at most {$maxPerOrder} voucher(s) per order.",
                'vouchers' => [],
                'total_applied' => 0.0,
            ];
        }

        $tz = $settings['timezone'] ?? 'UTC';
        $today = Carbon::now($tz)->toDateString();
        $autoExpire = ! empty($settings['auto_expire']);
        $allowMultipleOrders = ! empty($settings['allow_multiple_orders']);
        $allowPartial = ! empty($settings['allow_partial_redemption']);
        $allowSplit = ! empty($settings['allow_split_payment']);

        $vouchers = [];
        $remaining = max(0.0, $orderTotal);
        $totalApplied = 0.0;

        foreach ($codes as $code) {
            $voucher = EcommerceVoucher::whereRaw('UPPER(code) = ?', [$code])->first();
            if (! $voucher) {
                return ['valid' => false, 'message' => "Invalid voucher code: {$code}.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            if ($autoExpire && $voucher->status === EcommerceVoucher::STATUS_ACTIVE && $voucher->expires_at && $voucher->expires_at->format('Y-m-d') < $today) {
                $voucher->update(['status' => EcommerceVoucher::STATUS_EXPIRED]);
            }

            if ($voucher->status !== EcommerceVoucher::STATUS_ACTIVE) {
                return ['valid' => false, 'message' => "Voucher {$code} is {$voucher->status}.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            if ((float) $voucher->balance <= 0) {
                return ['valid' => false, 'message' => "Voucher {$code} has no remaining balance.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            if (! $allowMultipleOrders && ($voucher->last_used_at !== null || (float) $voucher->balance < (float) $voucher->amount)) {
                return ['valid' => false, 'message' => "Voucher {$code} has already been used and cannot be redeemed on multiple orders.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            if ($voucher->usage_type === 'single' && ($voucher->last_used_at !== null || (float) $voucher->balance < (float) $voucher->amount)) {
                return ['valid' => false, 'message' => "Single-use voucher {$code} has already been redeemed.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            if ($voucher->usage_type === 'multi' && $voucher->max_uses && (int) $voucher->use_count >= (int) $voucher->max_uses) {
                return ['valid' => false, 'message' => "Voucher {$code} has reached its limit of {$voucher->max_uses} uses.", 'vouchers' => [], 'total_applied' => 0.0];
            }

            $balance = (float) $voucher->balance;
            if (! $allowPartial && $remaining < $balance) {
                return [
                    'valid' => false,
                    'message' => "Partial voucher redemption is disabled; order total must be at least $" . number_format($balance, 2) . " to use {$code}.",
                    'vouchers' => [],
                    'total_applied' => 0.0,
                ];
            }

            $deduct = min($remaining, $balance);
            $remaining = round($remaining - $deduct, 2);
            $totalApplied = round($totalApplied + $deduct, 2);
            $vouchers[] = ['voucher' => $voucher, 'deduct' => $deduct];
        }

        if (! $allowSplit && $totalApplied < round($orderTotal, 2)) {
            return [
                'valid' => false,
                'message' => 'Split payment is disabled; voucher balance must cover the full order total.',
                'vouchers' => [],
                'total_applied' => 0.0,
            ];
        }

        return [
            'valid' => true,
            'message' => null,
            'vouchers' => $vouchers,
            'total_applied' => $totalApplied,
        ];
    }

    /**
     * Deduct validated vouchers for a placed order and record audit logs + metadata.
     */
    public static function redeemForOrder(EcommerceOrder $order, array $validatedVouchers, ?int $userId = null): float
    {
        if (empty($validatedVouchers)) {
            return 0.0;
        }

        $appliedMeta = [];
        $totalApplied = 0.0;

        foreach ($validatedVouchers as $entry) {
            /** @var EcommerceVoucher $voucher */
            $voucher = $entry['voucher'];
            $deduct = (float) $entry['deduct'];
            if ($deduct <= 0) {
                continue;
            }

            $oldBalance = (float) $voucher->balance;
            $newBalance = max(0.0, round($oldBalance - $deduct, 2));
            $useCount = (int) ($voucher->use_count ?? 0) + 1;
            // Fully redeemed when the money is gone, or a Multi Use voucher has used up its allowed times.
            $limitReached = $voucher->usage_type === 'multi' && $voucher->max_uses && $useCount >= (int) $voucher->max_uses;
            $newStatus = ($newBalance <= 0 || $limitReached) ? EcommerceVoucher::STATUS_REDEEMED : EcommerceVoucher::STATUS_ACTIVE;

            $voucher->update([
                'balance' => $newBalance,
                'status' => $newStatus,
                'use_count' => $useCount,
                'last_used_at' => now(),
            ]);

            EcommerceVoucherLog::create([
                'voucher_id' => $voucher->id,
                'log_type' => 'activity',
                'action' => 'Redeemed',
                'details' => sprintf('$%s applied to Order #%s', number_format($deduct, 2), $order->order_number)
                    . ($voucher->usage_type === 'multi' && $voucher->max_uses ? sprintf(' (use %d of %d)', $useCount, (int) $voucher->max_uses) : ''),
                'order_number' => $order->order_number,
                'amount_used' => $deduct,
                'remaining_balance' => $newBalance,
                'performed_by' => 'System',
                'performed_by_id' => $userId,
            ]);

            $appliedMeta[] = ['code' => $voucher->code, 'amount' => $deduct];
            $totalApplied = round($totalApplied + $deduct, 2);
        }

        $meta = is_array($order->metadata) ? $order->metadata : [];
        $meta['vouchers_applied'] = $appliedMeta;
        $meta['voucher_deduction'] = $totalApplied;
        $order->update(['metadata' => $meta]);

        return $totalApplied;
    }

    /**
     * Restore redeemed voucher amounts when an order is cancelled/refunded/voided (if enabled in settings).
     */
    public static function restoreForOrder(EcommerceOrder $order, ?int $actorId = null, string $actorName = 'Admin'): float
    {
        // Returns whatever voucher balance this order still holds (partial refunds already returned are skipped).
        return \App\Services\OrderTenderRefundService::restoreVouchers($order, null, 'order cancelled', $actorId, $actorName);
    }

    /** Runs scheduled voids and expires vouchers past their date (on every list and every hour). */
    public static function syncExpired(): void
    {
        $settings = EcommerceVoucherSetting::current();
        $today = Carbon::now($settings['timezone'] ?? 'UTC')->toDateString();

        // Process scheduled voids whose date has arrived
        $scheduled = EcommerceVoucher::query()
            ->where('status', EcommerceVoucher::STATUS_ACTIVE)
            ->whereNotNull('scheduled_void_at')
            ->whereDate('scheduled_void_at', '<=', $today)
            ->get();

        foreach ($scheduled as $v) {
            $cancelRemaining = ! empty($settings['cancel_remaining_on_void']);
            $v->update([
                'status' => EcommerceVoucher::STATUS_VOIDED,
                'balance' => $cancelRemaining ? 0 : $v->balance,
            ]);
            EcommerceVoucherLog::create([
                'voucher_id' => $v->id,
                'log_type' => 'activity',
                'action' => 'Voucher Voided',
                'details' => 'Scheduled void executed' . ($v->void_reason ? ': ' . $v->void_reason : ''),
                'performed_by' => 'System',
            ]);
        }

        if (empty($settings['auto_expire'])) {
            return;
        }

        EcommerceVoucher::query()
            ->where('status', EcommerceVoucher::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<', $today)
            ->get()
            // One by one, so the customer of each voucher is emailed (CustomerEmailTriggers).
            ->each(fn (EcommerceVoucher $v) => $v->update(['status' => EcommerceVoucher::STATUS_EXPIRED]));
    }

    /**
     * Send expiration reminder emails for vouchers expiring in `notify_lead_days`.
     */
    public static function sendExpiryReminders(): int
    {
        $settings = EcommerceVoucherSetting::current();
        if (empty($settings['notify_before_expiry'])) {
            return 0;
        }

        $leadDays = max(1, (int) ($settings['notify_lead_days'] ?? 7));
        $tz = $settings['timezone'] ?? 'UTC';
        $targetDate = Carbon::now($tz)->addDays($leadDays)->toDateString();

        $vouchers = EcommerceVoucher::query()
            ->where('status', EcommerceVoucher::STATUS_ACTIVE)
            ->whereNotNull('holder_email')
            // Any voucher inside the window, so a missed night is caught up the next day.
            ->whereDate('expires_at', '<=', $targetDate)
            ->whereDate('expires_at', '>=', Carbon::now($tz)->toDateString())
            ->get();

        $sent = 0;
        foreach ($vouchers as $voucher) {
            $alreadySent = EcommerceVoucherLog::query()
                ->where('voucher_id', $voucher->id)
                ->where('action', 'Expiry Reminder Sent')
                ->where('details', 'like', '%' . $voucher->expires_at->toDateString() . '%')
                ->exists();

            if ($alreadySent) {
                continue;
            }

            // Only vouchers that still have something to use.
            if ((float) $voucher->balance <= 0 && $voucher->usage_type !== 'multi') {
                continue;
            }
            \App\Support\CustomerEmailTriggers::voucher('voucher_expiring', $voucher, [], ['once' => 'voucher-' . $voucher->id . '-' . $targetDate]);

            EcommerceVoucherLog::create([
                'voucher_id' => $voucher->id,
                'log_type' => 'activity',
                'action' => 'Expiry Reminder Sent',
                'details' => "Reminder of the expiration on {$voucher->expires_at->toDateString()} sent to {$voucher->holder_email}",
                'performed_by' => 'System',
            ]);
            $sent++;
        }

        return $sent;
    }
}
