<?php

namespace App\Services;

use App\Models\EcommerceReturn;

/** The parts of a return or refund claim its customer may see. */
class ReturnCustomerView
{
    public static function summary(EcommerceReturn $r): array
    {
        return [
            'id' => $r->id,
            'return_number' => $r->return_number,
            'refund_origin' => $r->refund_origin ?: 'return_refund',
            'claim_type' => $r->claim_type,
            'status' => strtolower((string) $r->status),
            'return_status' => $r->return_status,
            'return_status_detail' => $r->return_status_detail,
            'reason' => $r->reason,
            'decline_reason' => $r->decline_reason,
            'resolution' => $r->resolution,
            'refund_amount' => (float) $r->refund_amount,
            'approved_amount' => (float) $r->approved_amount,
            'refund_method' => $r->refund_method,
            'return_items' => $r->return_items,
            'requested_at' => ($r->requested_at ?: $r->created_at)?->toIso8601String(),
            'approved_at' => $r->approved_at?->toIso8601String(),
            'refunded_at' => $r->refunded_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
