<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceWalletTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'balance_after',
        'description',
        'status',
        'reference_id',
        'transaction_number',
        'balance_type',
        'category',
        'reason',
        'internal_note',
        'expires_at',
        'performed_by',
        'performed_by_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
    ];

    /** Every row gets its own random number: the transaction ID customers read. */
    protected static function booted(): void
    {
        static::creating(function (self $row) {
            if (self::hasNumbers()) {
                $row->transaction_number ??= self::newNumber(strtolower($row->category . ' ' . $row->type . ' ' . $row->balance_type));
            } else {
                unset($row->transaction_number); // the update of the database did not run yet
            }
        });
    }

    private static ?bool $numbers = null;

    private static function hasNumbers(): bool
    {
        return self::$numbers ??= \Illuminate\Support\Facades\Schema::hasColumn('ecommerce_wallet_transactions', 'transaction_number');
    }

    /** "MC-2026-482913", "ADJ-..." for an adjustment, "REF-..." for a refund, "SC-..." for store credit. */
    public static function newNumber(string $kind = ''): string
    {
        $prefix = match (true) {
            str_contains($kind, 'store_credit') => 'SC-',
            str_contains($kind, 'adjust') => 'ADJ-',
            str_contains($kind, 'refund') => 'REF-',
            default => 'MC-',
        };
        do {
            $number = $prefix . now()->format('Y') . '-' . sprintf('%06d', random_int(0, 999999));
        } while (self::hasNumbers() && self::where('transaction_number', $number)->exists());

        return $number;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
