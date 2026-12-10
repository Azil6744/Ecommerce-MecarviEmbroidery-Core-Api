<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcommerceVoucherLog extends Model
{
    protected $fillable = [
        'voucher_id',
        'log_type',
        'action',
        'details',
        'order_number',
        'amount_used',
        'remaining_balance',
        'performed_by',
        'performed_by_id',
    ];

    protected $casts = [
        'amount_used' => 'decimal:2',
        'remaining_balance' => 'decimal:2',
    ];

    public function voucher()
    {
        return $this->belongsTo(EcommerceVoucher::class, 'voucher_id');
    }
}
