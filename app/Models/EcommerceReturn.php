<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceReturn extends Model
{
    use HasFactory;

    protected $fillable = [
        'return_number',
        'user_id',
        'order_id',
        'order_number',
        'customer_name',
        'reason',
        'return_items',
        'status',
        'return_status',
        'return_status_detail',
        'refund_amount',
        'items_subtotal',
        'estimated_refund_amount',
        'approved_amount',
        'approved_by',
        'admin_note',
        'refund_method',
        'payment_method_details',
        'currency',
        'return_address',
        'evidence_urls',
        'adjustments',
        'requested_at',
        'approved_at',
        'refunded_at',
        'cancelled_at',
        'cancellation_reason',
        'cancellation_details',
        'resolution',
        'item_condition',
        'return_method',
        'customer_notes',
        'customer_response',
        'requested_info',
        'return_window_days',
        'return_window_deadline',
        'refund_origin',
        'claim_type',
        'who_pays_shipping',
        'rma_number',
        'received_at',
        'inspection_condition',
        'inspection_notes',
        'inspection_evidence',
        'inspection_report',
        'decline_reason',
        'decline_details',
        'customer_explanation',
        'return_tracking_carrier',
        'return_tracking_number',
        'return_shipping_date',
        'return_estimated_delivery',
        'return_shipping_label_urls',
        'return_receipt_urls',
        'customer_declaration_confirmed',
        'return_tracking_status',
        'return_tracking_submitted_at',
    ];

    protected $casts = [
        'refund_amount' => 'decimal:2',
        'items_subtotal' => 'decimal:2',
        'estimated_refund_amount' => 'decimal:2',
        'approved_amount' => 'decimal:2',
        'return_window_days' => 'integer',
        'return_items' => 'array',
        'adjustments' => 'array',
        'evidence_urls' => 'array',
        'return_shipping_label_urls' => 'array',
        'return_receipt_urls' => 'array',
        'customer_declaration_confirmed' => 'boolean',
        'inspection_evidence' => 'array',
        'inspection_report' => 'array',
        'payment_method_details' => 'array',
        'requested_info' => 'array',
        'requested_at' => 'datetime',
        'received_at' => 'datetime',
        'approved_at' => 'datetime',
        'refunded_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'return_shipping_date' => 'date',
        'return_estimated_delivery' => 'date',
        'return_tracking_submitted_at' => 'datetime',
        'return_window_deadline' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }

    protected static function booted()
    {
        // The order's activity log follows every return / refund request.
        static::created(fn ($r) => $r->logOnOrder(true));
        static::updated(function ($r) {
            if ($r->wasChanged('status')) {
                $r->logOnOrder(false);
            }
        });

        static::updated(function ($return) {
            // Approving a return only authorizes sending the item back; commission changes when money is refunded.
            $trigger = ['completed', 'refunded'];

            // Replacements must never trigger refund commission clawbacks
            if (in_array(strtolower((string) $return->resolution), ['replacement', 'different_product'], true)
                || strtolower((string) $return->claim_type) === 'replacement') {
                return;
            }

            // Deduct once per return: only on the transition INTO completed/refunded,
            // never on later moves between them (previously every move deducted again).
            if (!$return->wasChanged('status')
                || !in_array($return->status, $trigger, true)
                || in_array($return->getOriginal('status'), $trigger, true)) {
                return;
            }

            try {
                \DB::transaction(function () use ($return) {
                    $commission = \App\Models\EcommerceReferralCommission::where('order_id', $return->order_id)
                        ->where('source_type', '!=', \App\Services\AffiliateCommissionService::SOURCE_SIGNUP)
                        ->whereIn('status', ['pending', 'approved', 'completed', 'partially_reversed'])
                        ->lockForUpdate()
                        ->first();

                    if (!$commission) {
                        return;
                    }

                    $order = $return->order;
                    $orderTotal = (float) ($order ? ($order->subtotal ?: $order->total_amount) : $commission->order_amount);
                    $refundAmount = (float) $return->refund_amount;
                    $net = \App\Services\AffiliateCommissionService::netAmount($commission);
                    $gross = (float) $commission->commission_amount;

                    // If refund amount is zero or covers the full order, treat as full refund
                    $isFullRefund = ($refundAmount <= 0) || ($refundAmount >= $orderTotal);

                    // partially_refunded_action = "Void Full Commission" voids everything on any refund
                    $partialAction = \App\Services\AffiliateCommissionService::settings()['partially_refunded_action'] ?? '';
                    if (stripos((string) $partialAction, 'void') !== false) {
                        $isFullRefund = true;
                    }

                    $deduction = $isFullRefund
                        ? $net
                        : min($net, round($gross * ($refundAmount / ($orderTotal ?: 1.00)), 2));

                    if ($deduction <= 0) {
                        return;
                    }

                    $label = '#' . ($order ? $order->order_number : $return->order_number);

                    if (in_array($commission->status, ['pending', 'approved'], true)) {
                        // Not paid yet: just reduce what will be credited.
                        $newRefunded = round((float) $commission->refunded_amount + $deduction, 2);
                        if ($newRefunded >= $gross - 0.001) {
                            $commission->update(['refunded_amount' => $gross, 'status' => 'cancelled']);
                        } else {
                            $commission->update(['refunded_amount' => $newRefunded]);
                        }
                    } else {
                        // Already paid: claw back from the wallet (cumulative, capped, idempotent per amount).
                        try {
                            \App\Services\AffiliateCommissionService::reverse(
                                $commission,
                                $deduction,
                                "Commission deduction for order {$label} return",
                                'Affiliate Deduction'
                            );
                        } catch (\DomainException $e) {
                            $commission->update([
                                'flagged' => true,
                                'flag_reason' => 'Return clawback failed: ' . $e->getMessage(),
                            ]);
                        }
                    }

                    $commission->refresh();
                    if (in_array($commission->status, ['cancelled', 'reversed'], true)) {
                        \App\Services\AffiliateCommissionService::resetFirstPurchaseIfNone(
                            (int) $commission->referrer_id,
                            (int) $commission->referred_id
                        );
                    }
                });
            } catch (\Exception $e) {
                \Log::error('Referral commission deduction failed: ' . $e->getMessage());
            }
        });
    }

    private function logOnOrder(bool $created): void
    {
        try {
            $order = $this->order_id ? EcommerceOrder::find($this->order_id) : null;
            if (! $order) {
                return;
            }
            $refund = $this->refund_origin === 'direct_refund';
            $st = strtolower((string) $this->status);
            $after = $refund
                ? (in_array($st, ['refunded', 'completed'], true) ? null : ($st === 'processing' || $st === 'approved' ? 'refund_processing' : (in_array($st, ['declined', 'rejected', 'cancelled'], true) ? null : 'refund_requested')))
                : match (true) {
                    in_array($st, ['pending', 'return_requested', 'under_review', 'more_details_requested', 'investigation'], true) => 'return_requested',
                    in_array($st, ['approved', 'item_returned', 'item_received', 'inspection', 'resolution'], true) => 'return_in_progress',
                    $st === 'processing' => 'refund_processing',
                    in_array($st, ['refunded', 'completed'], true) => 'returned',
                    default => null,
                };
            // A closed request only clears the after-sales status it set itself.
            $own = ['refund_requested', 'refund_processing', 'return_requested', 'return_in_progress'];
            if ($after !== null || in_array((string) $order->after_sales_status, $own, true)) {
                $order->setAfterSales($after, null, null);
            }
            $kind = $refund ? 'Refund' : 'Return';
            $status = ucwords(str_replace('_', ' ', (string) $this->status));
            $order->logActivity(
                ($refund ? 'refund_' : 'return_') . ($created ? 'requested' : strtolower((string) $this->status)),
                $created ? "{$kind} Requested" : "{$kind} {$status}",
                trim(($this->return_number ? "{$this->return_number}. " : '') . ($created ? (string) $this->reason : "{$kind} request is now {$status}.")
                    . (in_array(strtolower((string) $this->status), ['refunded', 'completed'], true) && (float) ($this->approved_amount ?: $this->refund_amount) > 0 ? ' Amount: $' . number_format((float) ($this->approved_amount ?: $this->refund_amount), 2) . '.' : ''))
            );
        } catch (\Throwable $e) {
            \Log::warning('Return activity was not logged: ' . $e->getMessage());
        }
    }
}
