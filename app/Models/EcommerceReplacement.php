<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcommerceReplacement extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_AWAITING_CUSTOMER_RESPONSE = 'awaiting_customer_response';
    public const STATUS_AWAITING_PRODUCT_RETURN = 'awaiting_product_return';
    public const STATUS_ESCALATED = 'escalated';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PARTIALLY_APPROVED = 'partially_approved';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_LABELS = [
        self::STATUS_PENDING_REVIEW => 'Pending Review',
        self::STATUS_UNDER_REVIEW => 'Under Review',
        self::STATUS_AWAITING_CUSTOMER_RESPONSE => 'Awaiting Customer Response',
        self::STATUS_AWAITING_PRODUCT_RETURN => 'Awaiting Product Return',
        self::STATUS_ESCALATED => 'Escalated',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_PARTIALLY_APPROVED => 'Partially Approved',
        self::STATUS_DECLINED => 'Declined',
        self::STATUS_WITHDRAWN => 'Withdrawn',
        self::STATUS_EXPIRED => 'Expired',
        self::STATUS_COMPLETED => 'Completed',
    ];

    public const OPEN_STATUSES = [
        self::STATUS_PENDING_REVIEW,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_AWAITING_CUSTOMER_RESPONSE,
        self::STATUS_AWAITING_PRODUCT_RETURN,
        self::STATUS_ESCALATED,
    ];

    public const WITHDRAWABLE_STATUSES = [
        self::STATUS_PENDING_REVIEW,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_AWAITING_CUSTOMER_RESPONSE,
        self::STATUS_ESCALATED,
    ];

    /** Statuses in which staff can still approve, decline, escalate or ask for details. */
    public const DECIDABLE_STATUSES = self::WITHDRAWABLE_STATUSES;

    /** Approved and still being produced, shipped or waiting for the original item. */
    public const IN_PROGRESS_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_PARTIALLY_APPROVED,
        self::STATUS_AWAITING_PRODUCT_RETURN,
    ];

    /** Closed without a replacement being provided. */
    public const REJECTED_STATUSES = [
        self::STATUS_DECLINED,
        self::STATUS_WITHDRAWN,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'item_condition',
        'additional_instructions',
        'request_number',
        'rma_number',
        'user_id',
        'order_id',
        'order_number',
        'replacement_order_id',
        'status',
        'replacement_type',
        'reason',
        'description',
        'evidence_urls',
        'shipping_address',
        'shipping_address_changed',
        'shipping_address_verified',
        'shipping_cost_responsibility',
        'require_return',
        'return_tracking_carrier',
        'return_tracking_number',
        'return_shipped_at',
        'return_estimated_delivery_at',
        'return_shipping_documents',
        'return_declaration_confirmed_at',
        'return_received_at',
        'return_deadline_at',
        'replacement_tracking_carrier',
        'replacement_tracking_number',
        'shipped_at',
        'customer_response_deadline_at',
        'expires_at',
        'estimated_value',
        'requires_senior_approval',
        'escalated_to',
        'escalated_at',
        'escalation_reason',
        'approved_by',
        'approved_at',
        'declined_by',
        'declined_at',
        'decline_reason',
        'decline_details',
        'admin_notes',
        'supporting_documents',
        'withdrawn_at',
        'withdraw_reason',
        'withdraw_details',
        'completed_at',
        'review_flags',
        'original_shipping_address',
        'shipping_address_verified_by',
        'shipping_address_verified_at',
        'shipping_fee',
        'shipping_fee_status',
        'shipping_fee_reference',
        'fulfillment_method',
        'expired_at',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Replacement records cannot be deleted.'));
        // The original order's activity log follows the replacement request.
        $log = function (self $r, bool $created) {
            try {
                $order = $r->order_id ? EcommerceOrder::find($r->order_id) : null;
                $label = self::STATUS_LABELS[$r->status] ?? ucwords(str_replace('_', ' ', (string) $r->status));
                $after = match (true) {
                    in_array($r->status, self::OPEN_STATUSES, true) && $r->status !== self::STATUS_AWAITING_PRODUCT_RETURN => 'replacement_requested',
                    in_array($r->status, self::IN_PROGRESS_STATUSES, true) => 'replacement_in_progress',
                    $r->status === self::STATUS_COMPLETED => 'replacement_completed',
                    default => null,
                };
                if ($order && ($after !== null || in_array((string) $order->after_sales_status, ['replacement_requested', 'replacement_in_progress'], true))) {
                    $order->setAfterSales($after);
                }
                $order?->logActivity($created ? 'replacement_requested' : 'replacement_' . $r->status,
                    $created ? 'Replacement Requested' : 'Replacement ' . $label,
                    trim($r->request_number . '. ' . ($created ? (string) $r->reason : "Replacement request is now {$label}.")));
            } catch (\Throwable $e) {
                \Log::warning('Replacement activity was not logged: ' . $e->getMessage());
            }
        };
        static::created(fn (self $r) => $log($r, true));
        static::updated(fn (self $r) => $r->wasChanged('status') ? $log($r, false) : null);
    }

    protected $casts = [
        'review_flags' => 'array',
        'original_shipping_address' => 'array',
        'shipping_address_verified_at' => 'datetime',
        'shipping_fee' => 'decimal:2',
        'expired_at' => 'datetime',
        'evidence_urls' => 'array',
        'shipping_address' => 'array',
        'supporting_documents' => 'array',
        'shipping_address_changed' => 'boolean',
        'shipping_address_verified' => 'boolean',
        'require_return' => 'boolean',
        'requires_senior_approval' => 'boolean',
        'estimated_value' => 'decimal:2',
        'return_shipped_at' => 'datetime',
        'return_estimated_delivery_at' => 'date',
        'return_shipping_documents' => 'array',
        'return_declaration_confirmed_at' => 'datetime',
        'return_received_at' => 'datetime',
        'return_deadline_at' => 'datetime',
        'shipped_at' => 'datetime',
        'customer_response_deadline_at' => 'datetime',
        'expires_at' => 'datetime',
        'escalated_at' => 'datetime',
        'approved_at' => 'datetime',
        'declined_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }

    public function replacementOrder()
    {
        return $this->belongsTo(EcommerceOrder::class, 'replacement_order_id');
    }

    public function items()
    {
        return $this->hasMany(EcommerceReplacementItem::class, 'replacement_id');
    }

    public function messages()
    {
        return $this->hasMany(EcommerceReplacementMessage::class, 'replacement_id')->orderBy('created_at');
    }

    public function auditLogs()
    {
        return $this->hasMany(EcommerceReplacementAuditLog::class, 'replacement_id')->orderByDesc('created_at');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function decliner()
    {
        return $this->belongsTo(User::class, 'declined_by');
    }

    public function escalatedAdmin()
    {
        return $this->belongsTo(User::class, 'escalated_to');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucwords(str_replace('_', ' ', (string) $this->status));
    }

    public static function generateRequestNumber(): string
    {
        do {
            $num = '#REP-' . now()->format('Y') . '-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT);
        } while (self::withTrashed()->where('request_number', $num)->exists());

        return $num;
    }

    public function addReviewFlag(string $code, string $message): void
    {
        $flags = collect($this->review_flags ?? [])->reject(fn ($f) => ($f['code'] ?? '') === $code)->values()->all();
        $flags[] = ['code' => $code, 'message' => $message];
        $this->review_flags = $flags;
    }

    public function recordAudit(string $action, ?array $oldValues = null, ?array $newValues = null, ?User $actor = null): EcommerceReplacementAuditLog
    {
        $actor = $actor ?: auth()->user();

        return $this->auditLogs()->create([
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role ?? 'system',
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
