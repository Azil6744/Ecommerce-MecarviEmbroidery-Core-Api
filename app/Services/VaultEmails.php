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
        self::send($event, $user, $extra + [
            'amount' => self::money(abs($amount)),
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
