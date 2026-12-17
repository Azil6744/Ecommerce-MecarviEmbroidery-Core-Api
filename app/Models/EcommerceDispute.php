<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceDispute extends Model
{
    use HasFactory;

    protected $fillable = [
        'dispute_number',
        'user_id',
        'order_number',
        'customer_name',
        'dispute_type_id',
        'dispute_type_name',
        'type',
        'status',
        'description',
        'items',
        'answers',
        'expected_resolution',
        'admin_notes',
        'email',
        'phone',
        'amount',
        'evidence',
        'reason',
        'category',
        'related_to',
        'transaction_id',
        'transaction_date',
        'payment_method',
        'resolution_type',
        'resolution_status',
        'resolution_date',
        'resolution_amount',
        'refund_method',
        'resolution_message',
        'resolution_notes',
        'resolution_files',
        'resolved_by',
        'resolution_updated_at',
    ];

    /** Statuses in workflow order (admin Disputes Management, 2026-12-16). */
    public const STATUSES = [
        'Open',
        'Under Review',
        'Awaiting Customer Response',
        'Escalated',
        'Resolution In Progress',
        'Resolved',
        'Denied',
        'Completed',
        'Cancelled',
    ];

    /** One of STATUSES for any spelling ("UNDER REVIEW", "under_review", "Awaiting Response", "closed"...). */
    public static function normalizeStatus(?string $status): string
    {
        $key = strtolower(trim(str_replace('_', ' ', (string) $status)));
        foreach (self::STATUSES as $s) {
            if (strtolower($s) === $key) {
                return $s;
            }
        }

        return match ($key) {
            'awaiting response', 'pending' => 'Awaiting Customer Response',
            'in progress', 'in review' => 'Under Review',
            'closed', 'declined', 'rejected' => 'Denied',
            'canceled' => 'Cancelled',
            '' => 'Open',
            default => (string) $status,
        };
    }

    /** Cases the customer can no longer reply to or edit. */
    public const FINAL_STATUSES = ['Denied', 'Completed', 'Cancelled'];

    protected $casts = [
        'amount' => 'decimal:2',
        'evidence' => 'array',
        'items' => 'array',
        'answers' => 'array',
        'resolution_files' => 'array',
        'resolution_amount' => 'decimal:2',
        'transaction_date' => 'date',
        'resolution_date' => 'date',
        'resolution_updated_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_number', 'order_number');
    }

    public function disputeType()
    {
        return $this->belongsTo(EcommerceDisputeType::class, 'dispute_type_id');
    }

    public function messages()
    {
        return $this->hasMany(EcommerceDisputeMessage::class, 'ecommerce_dispute_id')->oldest();
    }

    public function activities()
    {
        return $this->hasMany(EcommerceDisputeActivity::class, 'ecommerce_dispute_id');
    }
}
