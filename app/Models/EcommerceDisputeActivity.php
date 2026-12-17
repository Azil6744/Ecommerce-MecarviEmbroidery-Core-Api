<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row of a dispute's Activity Log (also drives the Dispute Timeline). */
class EcommerceDisputeActivity extends Model
{
    protected $fillable = [
        'ecommerce_dispute_id',
        'event',
        'status',
        'title',
        'description',
        'actor_role',
        'actor_name',
        'actor_department',
    ];

    public function dispute()
    {
        return $this->belongsTo(EcommerceDispute::class, 'ecommerce_dispute_id');
    }
}
