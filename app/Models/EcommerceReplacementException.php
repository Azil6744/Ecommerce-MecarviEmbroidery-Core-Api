<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Senior-admin permission for one order to request a replacement after its eligibility period. */
class EcommerceReplacementException extends Model
{
    protected $fillable = [
        'order_id', 'order_number', 'reason', 'granted_by', 'valid_until', 'used_by_replacement_id', 'used_at',
    ];

    protected $casts = ['valid_until' => 'datetime', 'used_at' => 'datetime'];

    public static function activeFor(int $orderId): ?self
    {
        return static::where('order_id', $orderId)->whereNull('used_at')->where('valid_until', '>', now())->latest('id')->first();
    }
}
