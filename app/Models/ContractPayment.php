<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractPayment extends Model
{
    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2', 'due_date' => 'date', 'paid_at' => 'date'];

    public function contract()
    {
        return $this->belongsTo(Contract::class);
    }
}
