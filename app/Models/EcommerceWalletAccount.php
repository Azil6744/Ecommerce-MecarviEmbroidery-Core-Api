<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcommerceWalletAccount extends Model
{
    protected $fillable = [
        'user_id', 'wallet_code', 'vault_number', 'wallet_type', 'status',
        'store_credit_balance', 'store_credit_issued_total', 'store_credit_redeemed_total',
        'disable_reason', 'disable_description', 'disable_effective_at', 'disable_funds_action',
        'disabled_at', 'disabled_by', 'last_activity_at',
    ];

    protected $casts = [
        'store_credit_balance' => 'decimal:2',
        'store_credit_issued_total' => 'decimal:2',
        'store_credit_redeemed_total' => 'decimal:2',
        'disabled_at' => 'datetime',
        'last_activity_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $account) {
            $account->vault_number ??= self::newVaultNumber();
        });
    }

    /** A random, unused vault number in the form MV-XXXX-XXX (7 digits). */
    public static function newVaultNumber(array $exclude = []): string
    {
        do {
            $digits = str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
            $number = 'MV-' . substr($digits, 0, 4) . '-' . substr($digits, 4);
        } while (in_array($number, $exclude, true) || self::where('vault_number', $number)->exists());

        return $number;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
