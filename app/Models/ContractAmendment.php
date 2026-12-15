<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractAmendment extends Model
{
    public const STATUSES = ['pending', 'effective', 'superseded'];

    protected $guarded = [];

    protected $casts = ['effective_date' => 'date', 'new_end_date' => 'date', 'value_change' => 'decimal:2', 'applied' => 'boolean'];

    public function documents()
    {
        return $this->hasMany(ContractDocument::class, 'amendment_id');
    }
}
