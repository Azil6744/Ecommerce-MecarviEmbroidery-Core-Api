<?php

namespace App\Support;

use App\Models\EcommerceOrder;

/**
 * The order statuses, in the order an order goes through them, and which status may follow which.
 *
 * A new order starts as "pending" by itself; pending is never chosen by hand. The order then follows
 * the flow below; "On Hold" pauses it and "Cancelled" ends it before it has left. The last fulfillment
 * steps depend on how the customer gets the order: shipping, local delivery or store pickup.
 */
final class OrderStatus
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const PROOF_REQUIRED = 'order_proof_required';
    public const PROOF_SENT = 'order_proof_sent';
    public const AWAITING_PROOF_APPROVAL = 'awaiting_proof_approval';
    public const CONFIRMED = 'confirmed';
    public const IN_PRODUCTION = 'in_production';
    public const PRODUCTION_COMPLETE = 'production_complete';
    public const QUALITY_CONTROL = 'quality_control';
    public const PREPARING = 'preparing_for_shipment';
    public const SHIPPED = 'shipped';
    public const IN_TRANSIT = 'in_transit';
    public const PICKED_UP = 'picked_up';
    public const DELIVERY_EXCEPTION = 'delivery_exception';
    /** The package is on its way back. */
    public const RETURNED_TO_SENDER = 'returned_to_sender';
    /** The package has arrived back at the shop. */
    public const RETURN_RECEIVED = 'returned_to_sender_received';
    public const OUT_FOR_DELIVERY = 'out_for_delivery';
    public const DELIVERED = 'delivered';
    public const COMPLETED = 'completed';
    public const PARTIALLY_FULFILLED = 'partially_fulfilled';
    public const READY_FOR_PICKUP = 'ready_for_pickup';
    public const ON_HOLD = 'on_hold';
    public const CANCELLED = 'cancelled';

    /** Every status an admin can choose, in the order of the flow. */
    public const LABELS = [
        self::PROCESSING => 'Processing',
        self::PROOF_REQUIRED => 'Order Proof Required',
        self::PROOF_SENT => 'Order Proof Sent',
        self::AWAITING_PROOF_APPROVAL => 'Awaiting Order Proof Approval',
        self::CONFIRMED => 'Confirmed',
        self::IN_PRODUCTION => 'In-Production',
        self::PRODUCTION_COMPLETE => 'Production Complete',
        self::QUALITY_CONTROL => 'Quality Control',
        self::PREPARING => 'Preparing for Shipment/Delivery',
        self::SHIPPED => 'Shipped',
        self::IN_TRANSIT => 'In Transit',
        self::OUT_FOR_DELIVERY => 'Out for Delivery',
        self::DELIVERED => 'Delivered',
        self::COMPLETED => 'Completed',
        self::ON_HOLD => 'On-Hold',
        self::PARTIALLY_FULFILLED => 'Partially Fulfilled',
        self::READY_FOR_PICKUP => 'Ready for Pick Up',
        self::PICKED_UP => 'Picked Up',
        self::DELIVERY_EXCEPTION => 'Delivery Exception',
        self::RETURNED_TO_SENDER => 'Return to Sender',
        self::RETURN_RECEIVED => 'Returned to Sender',
        self::CANCELLED => 'Cancelled',
    ];


    /** Payment statuses an admin may set. */
    public const PAYMENT_LABELS = [
        'unpaid' => 'Unpaid',
        'payment_pending' => 'Payment Pending',
        'partially_paid' => 'Partially Paid',
        'paid' => 'Paid',
        'payment_failed' => 'Payment Failed',
        'payment_overdue' => 'Payment Overdue',
        'partially_refunded' => 'Partially Refunded',
        'refunded' => 'Refunded',
        'payment_disputed' => 'Payment Disputed',
    ];

    /** Other payment values written by older code, shown with the closest name. */
    private const PAYMENT_OTHER = [
        'failed' => 'Payment Failed', 'disputed' => 'Payment Disputed', 'pending' => 'Payment Pending',
        'pending_verification' => 'Payment Pending', 'chargeback' => 'Payment Disputed', 'complimentary' => 'Complimentary',
        'free' => 'Free', 'voided' => 'Voided', 'refund_pending' => 'Refund Pending',
    ];

    /** After-sales statuses: kept apart from the order status. */
    public const AFTER_SALES_LABELS = [
        'cancellation_requested' => 'Cancellation Requested',
        'return_requested' => 'Return Requested',
        'return_in_progress' => 'Return in Progress',
        'returned' => 'Returned',
        'refund_requested' => 'Refund Requested',
        'refund_processing' => 'Refund Processing',
        'replacement_requested' => 'Replacement Requested',
        'replacement_in_progress' => 'Replacement in Progress',
        'replacement_completed' => 'Replacement Completed',
        'order_disputed' => 'Order Disputed',
    ];

    public static function paymentLabel(?string $status): string
    {
        $s = strtolower(trim((string) $status));

        return self::PAYMENT_LABELS[$s] ?? self::PAYMENT_OTHER[$s] ?? ($s === '' ? 'Unpaid' : ucwords(str_replace('_', ' ', $s)));
    }

    public static function afterSalesLabel(?string $status): ?string
    {
        $s = strtolower(trim((string) $status));

        return $s === '' ? null : (self::AFTER_SALES_LABELS[$s] ?? ucwords(str_replace('_', ' ', $s)));
    }

    /** Older status names that may still be stored on orders. */
    public const LEGACY = [
        'payment_pending' => self::PENDING,
        'proof_ready' => self::PROOF_SENT,
        'proof_revision' => self::AWAITING_PROOF_APPROVAL,
        'approved' => self::CONFIRMED,
        'canceled' => self::CANCELLED,
    ];

    /** Nothing can change an order in these statuses any more. */
    public const FINAL = [self::COMPLETED, self::CANCELLED, 'refunded', 'voided', 'void'];

    /** Before production starts: the order can still be held, cancelled, or (by the customer) cancelled. */
    public const BEFORE_PRODUCTION = [self::PENDING, 'payment_pending', self::PROCESSING, self::PROOF_REQUIRED, self::PROOF_SENT, self::AWAITING_PROOF_APPROVAL, self::CONFIRMED, 'proof_ready', 'proof_revision', 'approved'];

    /** Made, being made, or being checked. */
    public const PRODUCTION = [self::IN_PRODUCTION, self::PRODUCTION_COMPLETE, self::QUALITY_CONTROL];

    /** Some or all items have left the shop (or are waiting at the counter). */
    public const FULFILLMENT = [self::PREPARING, self::PARTIALLY_FULFILLED, self::SHIPPED, self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::DELIVERY_EXCEPTION, self::RETURNED_TO_SENDER, self::RETURN_RECEIVED, self::READY_FOR_PICKUP, self::PICKED_UP];

    /** Something has already been handed over, so the order can no longer be held or cancelled. */
    public const HANDED_OVER = [self::PARTIALLY_FULFILLED, self::SHIPPED, self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::DELIVERY_EXCEPTION, self::DELIVERED, self::PICKED_UP, self::COMPLETED];

    /** The status that follows each one, before fulfillment-method rules and On-Hold / Cancelled. */
    private const NEXT = [
        self::PENDING => [self::PROCESSING],
        self::PROCESSING => [self::PROOF_REQUIRED, self::PROOF_SENT, self::CONFIRMED],
        // The proof is being made; it is sent next.
        self::PROOF_REQUIRED => [self::PROOF_SENT],
        self::PROOF_SENT => [self::AWAITING_PROOF_APPROVAL, self::CONFIRMED],
        self::AWAITING_PROOF_APPROVAL => [self::PROOF_SENT, self::CONFIRMED],
        self::CONFIRMED => [self::IN_PRODUCTION],
        self::IN_PRODUCTION => [self::PRODUCTION_COMPLETE],
        self::PRODUCTION_COMPLETE => [self::QUALITY_CONTROL],
        // Quality control may send the order back to production.
        self::QUALITY_CONTROL => [self::IN_PRODUCTION, self::PREPARING],
        self::PREPARING => [self::SHIPPED, self::OUT_FOR_DELIVERY, self::READY_FOR_PICKUP, self::PARTIALLY_FULFILLED],
        self::PARTIALLY_FULFILLED => [self::SHIPPED, self::OUT_FOR_DELIVERY, self::READY_FOR_PICKUP],
        self::SHIPPED => [self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::DELIVERED, self::DELIVERY_EXCEPTION, self::RETURNED_TO_SENDER],
        self::IN_TRANSIT => [self::OUT_FOR_DELIVERY, self::DELIVERED, self::DELIVERY_EXCEPTION, self::RETURNED_TO_SENDER],
        self::OUT_FOR_DELIVERY => [self::DELIVERED, self::DELIVERY_EXCEPTION, self::RETURNED_TO_SENDER],
        // The carrier or driver could not deliver: try again, or the package comes back.
        self::DELIVERY_EXCEPTION => [self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::DELIVERED, self::RETURNED_TO_SENDER],
        // Back at the shop: prepare it again (and ship it again), or cancel and refund.
        self::RETURNED_TO_SENDER => [self::RETURN_RECEIVED, self::PREPARING, self::CANCELLED],
        self::RETURN_RECEIVED => [self::PREPARING, self::CANCELLED],
        self::READY_FOR_PICKUP => [self::PICKED_UP],
        self::PICKED_UP => [self::COMPLETED],
        self::DELIVERED => [self::COMPLETED],
    ];

    /** Which statuses each way of getting the order uses. */
    private const METHOD_ONLY = [
        self::SHIPPED => ['shipping'],
        self::IN_TRANSIT => ['shipping'],
        self::OUT_FOR_DELIVERY => ['shipping', 'local_delivery'],
        self::DELIVERED => ['shipping', 'local_delivery'],
        self::DELIVERY_EXCEPTION => ['shipping', 'local_delivery'],
        self::RETURNED_TO_SENDER => ['shipping', 'local_delivery'],
        self::RETURN_RECEIVED => ['shipping', 'local_delivery'],
        self::READY_FOR_PICKUP => ['pickup'],
        self::PICKED_UP => ['pickup'],
    ];

    public static function normalize(?string $status): string
    {
        $status = strtolower(trim((string) $status));

        return self::LEGACY[$status] ?? ($status === '' ? self::PENDING : $status);
    }

    public static function label(?string $status): string
    {
        $status = self::normalize($status);

        return match ($status) {
            self::PENDING => 'Pending',
            'on_hold_awaiting_return' => 'On-Hold (Awaiting Return)',
            'refunded' => 'Refunded',
            'voided', 'void' => 'Voided',
            default => self::LABELS[$status] ?? ucwords(str_replace('_', ' ', $status)),
        };
    }

    public static function isFinal(?string $status): bool
    {
        return in_array(self::normalize($status), self::FINAL, true);
    }

    /** shipping | local_delivery | pickup, from what the customer chose at checkout. */
    public static function fulfillmentMethod(EcommerceOrder $order): string
    {
        $method = strtolower((string) $order->shipping_method);
        if ($order->pickup_location_id || preg_match('/pick\s*-?\s*up/', $method)) {
            return 'pickup';
        }
        if (str_contains($method, 'local')) {
            return 'local_delivery';
        }

        return 'shipping';
    }

    public static function methodLabel(string $method): string
    {
        return match ($method) {
            'pickup' => 'Store Pickup',
            'local_delivery' => 'Local Delivery',
            default => 'Shipping',
        };
    }

    /**
     * The statuses an admin may choose: every status except the current one, in the order of the list.
     * The admin decides the order of steps; nothing is skipped or locked.
     */
    public static function nextFor(string $from, string $method, ?string $heldFrom = null): array
    {
        $from = self::normalize($from);

        return array_values(array_filter(array_keys(self::LABELS), fn ($s) => $s !== $from));
    }
}
