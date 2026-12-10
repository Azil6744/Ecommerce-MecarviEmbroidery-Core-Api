<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Invoice, estimate or credit memo made with the admin Sales & CRM builders.
 */
class SalesDocument extends Model
{
    public const TYPES = ['invoice', 'estimate', 'credit_memo'];

    public const PREFIX = ['invoice' => 'INV', 'estimate' => 'EST', 'credit_memo' => 'CM'];

    protected $guarded = [];

    protected $casts = [
        'customer' => 'array',
        'details' => 'array',
        'items' => 'array',
        'charges' => 'array',
        'totals' => 'array',
        'attachments' => 'array',
        'total' => 'decimal:2',
    ];

    /** Adds one entry to the invoice Activity Log kept in details.activity (newest last). */
    public static function withActivity(array $details, string $action, string $label, ?string $note = null, ?User $actor = null): array
    {
        $details['activity'] = array_values($details['activity'] ?? []);
        $details['activity'][] = ['action' => $action, 'label' => $label, 'note' => $note, 'by' => $actor?->name ?? auth()->user()?->name, 'at' => now()->toIso8601String()];

        return $details;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }
}
