<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A staff note on an order, or a reply to one. Staff only; never shown to the customer. */
class EcommerceOrderNote extends Model
{
    protected $fillable = [
        'order_id', 'parent_id', 'user_id', 'author_name', 'author_role', 'body',
        'attachment_path', 'attachment_name', 'attachment_size',
    ];

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }

    public function replies()
    {
        return $this->hasMany(self::class, 'parent_id')->oldest('id');
    }
}
