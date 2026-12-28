<?php

namespace App\Services;

use App\Models\EcommerceWalletAccount;
use App\Models\User;

/** Mecarvi Vault emails: Mecarvi Cash and store credit are always named separately. */
class VaultEmails
{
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
        self::send($event, $user, [
            'amount' => ($event === 'cash_adjusted' && $amount > 0 ? '+' : '') . self::money($event === 'cash_adjusted' ? $amount : abs($amount)),
            'description' => $description,
            'reason' => in_array($event, ['cash_adjusted', 'cash_reversed'], true) ? ($meta['reason'] ?? null) : null,
            'reference_number' => $reference,
            'mecarvi_cash_balance' => self::money($balance),
        ], $reference ? ['once' => "{$event}-{$reference}-{$balance}"] : []);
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

    public static function status(User $user, EcommerceWalletAccount $account, bool $enabled, ?string $reason = null): void
    {
        self::send($enabled ? 'vault_enabled' : 'vault_disabled', $user, ['vault_number' => $account->vault_number, 'reason' => $enabled ? null : $reason]);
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
