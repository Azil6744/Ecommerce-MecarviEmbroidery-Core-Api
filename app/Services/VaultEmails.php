<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use App\Models\EcommerceWalletAccount;
use App\Models\EcommerceWalletTransaction;
use App\Models\User;
use App\Support\EmailModuleData;
use App\Support\EmailOrderData;

/** Mecarvi Vault emails: Mecarvi Cash and store credit are always named separately. */
class VaultEmails
{
    /** This reason closes a Vault for good; every other reason disables it. */
    public const CLOSED = 'Account Closure';

    /** Reasons our team still looks into. */
    private const REVIEWED = ['Suspected Fraud', 'Policy Violation'];

    /**
     * Mecarvi Cash movement, from the type and category of its ledger row.
     *
     * @param  float  $amount  positive = added, negative = taken
     */
    public static function cash(User $user, float $amount, string $type, string $description, ?string $reference, float $balance, array $meta = []): void
    {
        $type = strtolower($type);
        $category = strtolower((string) ($meta['category'] ?? ''));
        $isAdjustment = str_contains($category, 'adjust');
        $event = match (true) {
            preg_match('/\\brevers(al|ed)\\b/i', $description) === 1 => 'cash_reversed',
            $isAdjustment => 'cash_adjusted',
            $type === 'refund' || str_contains($category, 'refund') || ($amount > 0 && preg_match('/\\brefund/i', $description) === 1) => 'cash_refund_credited',
            $amount < 0 => 'cash_redeemed',
            default => 'cash_credited',
        };
        $number = ($meta['transaction_number'] ?? null)
            ?: ($reference ? EcommerceWalletTransaction::where('user_id', $user->id)->where('reference_id', $reference)->latest('id')->first()?->transaction_number : null)
            ?: EcommerceWalletTransaction::newNumber($event);
        $order = self::orderOf($user, $reference);
        $status = strtolower((string) ($meta['status'] ?? ''));
        $data = [
            'amount' => $event === 'cash_reversed' ? self::money(abs($amount)) : ($amount > 0 ? '+' : '') . self::money($amount),
            'previous_balance' => self::money($balance - $amount),
            'description' => $description,
            'reason' => self::why($event, $description, $meta),
            'reference_number' => $reference ?: $number,
            'transaction_id' => $number,
            // The number our team chose or saw while adjusting the balance.
            'adjustment_id' => $reference && str_starts_with($reference, 'WAD-') ? $reference : $number,
            'adjustment_type' => $amount > 0 ? 'Balance increase' : 'Balance decrease',
            'transaction_type' => match (true) {
                $event === 'cash_redeemed' => 'Redemption',
                $category === 'topup' || $type === 'deposit' => 'Deposit',
                str_contains($type, 'affiliate') => 'Affiliate earnings',
                default => 'Credit',
            },
            'transaction_date' => EmailOrderData::day(now()),
            'date' => EmailOrderData::day(now()),
            'status' => str_contains($status, 'pending') ? 'Pending' : 'Completed',
            'mecarvi_cash_balance' => self::money($balance),
            'currency' => EmailOrderData::currency(),
        ];
        if ($event === 'cash_refund_credited') {
            $data['refund_type'] = self::refundType($order, $amount, $description);
            $data['refund_reference'] = ltrim((string) (($meta['refund_reference'] ?? null) ?: ($order && $reference === $order->order_number . '-WREST' ? ((array) $order->metadata)['refund_reference'] ?? null : null) ?: $number), '#');
        }
        if ($order) {
            $data += ['order_number' => $order->order_number, 'order_date' => EmailOrderData::day($order->order_date ?: $order->created_at), 'order_total' => self::money((float) $order->total_amount)];
        } elseif ($event === 'cash_redeemed') {
            $data['wording'] = ['You’ve successfully redeemed Mecarvi Cash toward your recent order.' => 'You’ve successfully used your Mecarvi Cash.'];
        }
        self::send($event, $user, $data, ['once' => "{$event}-{$number}"]);
    }

    /** The order a ledger row belongs to: its number, its number with "-WREST" (payment given back) or its id. */
    private static function orderOf(User $user, ?string $reference): ?EcommerceOrder
    {
        $reference = preg_replace('/-WREST$/', '', trim((string) $reference));
        if ($reference === '') {
            return null;
        }

        return EcommerceOrder::where('user_id', $user->id)->where(fn ($q) => $q->where('order_number', $reference)
            ->when(ctype_digit($reference) && strlen($reference) < 10, fn ($q) => $q->orWhere('id', (int) $reference)))->first();
    }

    private static function refundType(?EcommerceOrder $order, float $amount, string $description): string
    {
        return match (true) {
            $order && ReturnRefundService::methodType('original', $order) === 'wallet' => $amount >= ReturnRefundService::orderPaid($order) - 0.009 ? 'Full refund' : 'Partial refund',
            (bool) $order => 'Order refund',
            stripos($description, 'membership') !== false => 'Membership refund',
            stripos($description, 'donation') !== false => 'Donation refund',
            stripos($description, 'gift card') !== false => 'Gift card refund',
            default => 'Refund',
        };
    }

    private static function why(string $event, string $description, array $meta): ?string
    {
        if (in_array($event, ['cash_adjusted', 'cash_reversed'], true)) {
            return $meta['reason'] ?? null;
        }

        return $event === 'cash_refund_credited' ? EmailModuleData::reason(($meta['reason'] ?? null) ?: $description) : null;
    }

    public static function credit(string $event, User $user, float $amount, string $description, ?string $reference, float $balance, array $extra = []): void
    {
        $taken = in_array($event, ['store_credit_reversed', 'store_credit_redeemed', 'store_credit_expired'], true);
        $day = \App\Support\CustomerEmailTriggers::day(now());
        self::send($event, $user, $extra + match ($event) {
            'store_credit_issued' => ['credit_id' => $reference, 'issued_date' => $day, 'status' => 'Active', 'reason' => $description,
                'wording' => filled($extra['expiry_date'] ?? null) ? [] : ['Use your Store Credit before the expiration date.' => 'Your Store Credit does not expire.']],
            'store_credit_reversed' => ['reversal_id' => $reference, 'reversal_type' => $balance > 0 ? 'Partial reversal' : 'Full balance', 'status' => 'Completed'],
            default => ['transaction_id' => $reference, 'transaction_date' => $day, 'status' => 'Completed'],
        } + [
            'currency' => 'USD',
            'date' => $day,
            'amount' => in_array($event, ['store_credit_expiring'], true) ? self::money(abs($amount)) : ($taken ? '-' : '+') . self::money(abs($amount)),
            'description' => $description,
            'reference_number' => $reference,
            'store_credit_balance' => self::money($balance),
        ], $reference ? ['once' => "{$event}-{$reference}-{$balance}"] : []);
    }

    /**
     * The Vault was re-enabled, disabled or closed.
     *
     * @param  array{cash?: float, credit?: float, action?: string}  $funds  balances before it was disabled and what was done with them; empty when they were kept
     */
    public static function status(User $user, EcommerceWalletAccount $account, bool $enabled, ?string $reason = null, array $funds = []): void
    {
        $closed = ! $enabled && $reason === self::CLOSED;
        $had = (float) ($funds['cash'] ?? 0) + (float) ($funds['credit'] ?? 0) > 0;
        $day = EmailOrderData::day(now());
        self::send($enabled ? 'vault_enabled' : ($closed ? 'vault_closed' : 'vault_disabled'), $user, [
            'vault_status' => $enabled ? 'Active' : ($closed ? 'Closed' : 'Disabled'),
            'vault_number' => $account->vault_number,
            'reason' => $enabled ? null : $reason,
            'review_note' => in_array($reason, self::REVIEWED, true) ? 'We’ll notify you once the review is complete.' : null,
            'date' => $day, 'enabled_date' => $day, 'disabled_date' => $day, 'closed_date' => $day,
            // A closed Vault shows what was in it.
            'mecarvi_cash_balance' => self::money($closed && $funds ? (float) $funds['cash'] : (float) WalletService::getWalletBalance($user)),
            'store_credit_balance' => self::money($closed && $funds ? (float) $funds['credit'] : (float) $account->store_credit_balance),
            'currency' => EmailOrderData::currency(),
            'wording' => ! $enabled && ! $closed && $had ? ['Your existing Mecarvi Cash and Store Credit balances remain in your Vault but cannot be used until it is re-enabled.' => ($funds['action'] ?? '') === 'refund' && (float) $funds['cash'] > 0
                ? 'A refund of your remaining Mecarvi Cash of ' . self::money((float) $funds['cash']) . ' to your original payment method has been requested.'
                : 'The remaining balances were removed from your Vault.'] : [],
        ]);
    }

    /** Welcome to a new customer's Vault: sent once, right after the account was made. */
    public static function opened(User $user): void
    {
        $account = MecarviCashService::account($user);
        if (empty(MecarviCashService::settings()['enabled']) || $account->status !== 'active') {
            return;
        }
        self::send('vault_opened', $user, [
            'vault_status' => 'Active',
            'vault_number' => $account->vault_number,
            'opened_date' => EmailOrderData::day($account->created_at ?: now()),
            'mecarvi_cash_balance' => self::money((float) $user->wallet_balance),
            'store_credit_balance' => self::money((float) $account->store_credit_balance),
            'currency' => EmailOrderData::currency(),
        ], ['once' => 'vault-opened-' . $user->id]);
    }

    private static function send(string $event, User $user, array $data, array $options = []): void
    {
        EmailNotificationService::queue($event, $data + ['customer_name' => $user->name], $user->email, $options + ['about' => $user]);
    }

    private static function money(float $value): string
    {
        return ($value < 0 ? '-' : '') . '$' . number_format(abs($value), 2);
    }
}
