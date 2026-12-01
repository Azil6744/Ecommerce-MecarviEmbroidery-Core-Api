<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceOrder extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'membership_discount_amount' => 'decimal:2',
        'membership_benefits_snapshot' => 'array',
        'membership_benefit_usage' => 'array',
        'tax_amount' => 'decimal:2',
        'tip_amount' => 'decimal:2',
        'donation_amount' => 'decimal:2',
        'loyalty_points_earned' => 'integer',
        'loyalty_points_redeemed' => 'integer',
        'order_date' => 'datetime',
        'estimated_delivery_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'metadata' => 'array',
        'is_replacement' => 'boolean',
    ];

    // Relationship with user
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Relationship with order items
    public function items()
    {
        return $this->hasMany(EcommerceOrderItem::class, 'order_id');
    }

    public function returns()
    {
        return $this->hasMany(EcommerceReturn::class, 'order_id');
    }

    public function replacements()
    {
        return $this->hasMany(EcommerceReplacement::class, 'order_id');
    }

    public function parentOrder()
    {
        return $this->belongsTo(self::class, 'parent_order_id');
    }

    public function replacementOrders()
    {
        return $this->hasMany(self::class, 'parent_order_id');
    }

    public function replacementRequest()
    {
        return $this->belongsTo(EcommerceReplacement::class, 'replacement_request_id');
    }

    // Generate order number
    public static function generateOrderNumber()
    {
        return 'ORD-' . date('Y') . '-' . str_pad(mt_rand(1, 999999), 6, '0', STR_PAD_LEFT);
    }

    public function proofs()
    {
        return $this->hasMany(EcommerceOrderProof::class, 'order_id');
    }

    public function verifications()
    {
        return $this->hasMany(EcommerceOrderVerification::class, 'order_id');
    }

    public function transactions()
    {
        return $this->hasMany(EcommerceOrderTransaction::class, 'order_id')->orderBy('id');
    }

    public function statusEvents()
    {
        return $this->hasMany(EcommerceOrderStatusEvent::class, 'order_id')->latest();
    }

    public function pickupLocation()
    {
        return $this->belongsTo(StorePickupLocation::class, 'pickup_location_id');
    }

    public function recordStatusEvent(string $status, string $label, ?string $note = null, ?int $userId = null): EcommerceOrderStatusEvent
    {
        return $this->statusEvents()->create([
            'user_id' => $userId ?: auth()->id(),
            'status' => $status,
            'label' => $label,
            'note' => $note,
        ]);
    }

    public function recordActivityAndNotify(string $eventKey, string $status, string $label, ?string $note = null, array $extraPayload = []): void
    {
        $this->recordStatusEvent($status, $label, $note);

        try {
            app(\App\Services\EmailNotificationService::class)->sendOrderEvent($eventKey, $this, array_merge([
                'reason' => $note ?: $label,
                'status_note' => $note,
            ], $extraPayload));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Failed to send order activity notification [{$eventKey}]: " . $e->getMessage());
        }
    }

    protected static function booted()
    {
        $processCommission = function ($order) {
            // Replacement orders must never generate affiliate commissions
            if ($order->is_replacement || ($order->order_type ?? 'standard') === 'replacement') {
                return;
            }

            $settings = \App\Services\AffiliateCommissionService::settings();
            $eligible = $settings['commission_eligible'] ?? 'After Order Is Completed';
            $isPaid = strtolower((string) $order->payment_status) === 'paid';
            $isCompleted = in_array(strtolower((string) ($order->order_status ?: $order->status)), ['completed', 'delivered'], true);

            // Never generate commissions for unpaid, failed, or pending payment orders
            if (!$isPaid) {
                return;
            }

            $shouldProcess = match ($eligible) {
                'Immediately upon Order Placement' => true,
                'After 14 Days Return Window'      => true, // 14-day hold is enforced during release by AffiliateCommissionService
                default                            => $isCompleted, // 'After Order Is Completed' requires both paid AND completed
            };

            if (!$shouldProcess) {
                return;
            }
            try {
                $user = $order->user;
                if (!$user && $order->user_id) {
                    $user = \App\Models\User::find($order->user_id);
                }
                // Handle guest checkout where referee used their registered/referred email
                if (!$user && !empty($order->customer_email)) {
                    $user = \App\Models\User::whereRaw('LOWER(email) = ?', [strtolower(trim($order->customer_email))])->first();
                }
                if (!$user) {
                    return;
                }

                \App\Services\AffiliateCommissionService::record(
                    $user,
                    \App\Services\AffiliateCommissionService::SOURCE_ORDER,
                    (string) $order->id,
                    max(0.0, (float) ($order->subtotal ?: $order->total_amount) - (float) ($order->discount_amount ?? 0) - (float) ($order->membership_discount_amount ?? 0)), // commission on the net amount actually paid for goods (after coupons/membership discounts)
                    $order->id,
                    request()?->ip()
                );
            } catch (\Throwable $e) {
                \Log::error('Referral commission failed: ' . $e->getMessage());
            }
        };

        static::created(function ($order) use ($processCommission) {
            $processCommission($order);
        });

        static::deleting(function ($order) {
            if ($order->is_replacement) {
                throw new \App\Exceptions\ReplacementException('Replacement orders cannot be deleted.', 403);
            }
        });

        static::updating(function ($order) {
            if ($order->is_replacement) {
                \App\Services\ReplacementOrderService::guardUpdate($order);
            } elseif ($order->isDirty(['status', 'payment_status'])) {
                \App\Services\OrderVerificationService::assertNotHeld($order, (string) $order->status);
                \App\Services\ReplacementOrderService::assertOriginalMayClose($order, (string) $order->status, (string) $order->payment_status);
            }
        });

        static::updated(function ($order) use ($processCommission) {
            if ($order->is_replacement) {
                // Complimentary: no commission, points or refunds. Its request follows its status.
                \App\Services\ReplacementOrderService::syncRequest($order);

                return;
            }

            $statusChanged = $order->wasChanged(['status', 'order_status', 'payment_status']);

            if ($statusChanged) {
                $processCommission($order);

                $currentStatus = strtolower((string) ($order->status ?: $order->order_status));
                $currentPaymentStatus = strtolower((string) $order->payment_status);

                // 1. Award Points After Order Completion — prevents awarding points for unpaid, incomplete, or replacement orders
                // The service decides (admin-configured availability trigger: after payment / production / shipped / completed / manual).
                if ($currentPaymentStatus === 'paid' && ! $order->is_replacement && ($order->order_type ?? 'standard') !== 'replacement') {
                    try {
                        \App\Services\LoyaltyService::releasePendingPoints($order);
                    } catch (\Throwable $e) {
                        \Log::error('Loyalty points release on order completion failed: ' . $e->getMessage());
                    }
                }

                // 2. Reverse Points on Refunds, voided or Cancellations — automatically adjusts previously awarded points
                $isReversalStatus = in_array($currentStatus, ['cancelled', 'canceled', 'refunded', 'voided', 'void', 'payment_failed', 'failed'], true);
                $isReversalPayment = in_array($currentPaymentStatus, ['refunded', 'voided', 'failed', 'payment_failed'], true);
                if ($isReversalStatus || $isReversalPayment) {
                    try {
                        $reason = "Order " . ($currentStatus ?: 'cancelled');
                        \App\Services\LoyaltyService::reverseOrderPoints($order, null, $reason);
                        \App\Services\LoyaltyService::restoreRedeemedPoints($order, "Restored redeemed points due to {$reason}");
                    } catch (\Throwable $e) {
                        \Log::error('Loyalty points reversal on order cancellation/refund failed: ' . $e->getMessage());
                    }
                }
            }

            // Cancelled / refunded orders must not earn commission (cancelled_orders_action).
            $cancelled = in_array(strtolower((string) ($order->status ?: $order->order_status)), ['cancelled', 'canceled'], true);
            $refunded = strtolower((string) $order->payment_status) === 'refunded';
            if (($cancelled || $refunded) && $statusChanged) {
                try {
                    \App\Services\AffiliateCommissionService::voidForOrder(
                        $order->id,
                        $refunded ? 'Order refunded' : 'Order cancelled'
                    );
                } catch (\Throwable $e) {
                    \Log::error('Referral commission void failed: ' . $e->getMessage());
                }
            }
        });
    }
}
