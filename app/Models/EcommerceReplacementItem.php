<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceReplacementItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'replacement_id',
        'original_order_item_id',
        'root_order_item_id',
        'product_id',
        'product_name',
        'sku',
        'specifications',
        'requested_qty',
        'approved_qty',
        'replacement_product_id',
        'replacement_product_name',
        'replacement_sku',
        'replacement_specs',
        'unit_price',
        'reason',
        'status',
    ];

    protected $casts = [
        'specifications' => 'array',
        'replacement_specs' => 'array',
        'requested_qty' => 'integer',
        'approved_qty' => 'integer',
        'unit_price' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $item) {
            $item->root_order_item_id ??= $item->original_order_item_id;
        });
        static::deleting(fn () => throw new \LogicException('Replacement records cannot be deleted.'));
    }

    public function replacement()
    {
        return $this->belongsTo(EcommerceReplacement::class, 'replacement_id');
    }

    public function originalOrderItem()
    {
        return $this->belongsTo(EcommerceOrderItem::class, 'original_order_item_id');
    }
}
